<?php declare(strict_types=1);

namespace App\Criticalmass\Participation\Calculator;

use App\Entity\Participation;
use App\Entity\Ride;
use App\Repository\ParticipationRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

class RideParticipationCalculator extends AbstractRideParticipationCalculator
{
    public function setRide(Ride $ride): RideParticipationCalculator
    {
        $this->ride = $ride;

        return $this;
    }

    /**
     * Zaehlt erst, wenn die Tour gesperrt ist: Sonst koennte von zwei gleichzeitigen Antworten
     * die mit dem aelteren Stand zuletzt schreiben.
     */
    public function calculate(): RideParticipationCalculator
    {
        /** @var EntityManagerInterface $em */
        $em = $this->registry->getManager();

        $em->wrapInTransaction(function (EntityManagerInterface $em): void {
            $em->lock($this->ride, LockMode::PESSIMISTIC_WRITE);

            $yes = $this->countParticipationsForRide('yes');
            $maybe = $this->countParticipationsForRide('maybe');
            $no = $this->countParticipationsForRide('no');

            // Direkt geschrieben, denn Doctrine vergleicht nur mit den Zahlen, die beim Laden
            // galten, und liesse eine inzwischen geaenderte Zeile stehen.
            $em->createQuery(sprintf('UPDATE %s r SET r.participationsNumberYes = :yes, r.participationsNumberMaybe = :maybe, r.participationsNumberNo = :no WHERE r = :ride', Ride::class))
                ->execute(['yes' => $yes, 'maybe' => $maybe, 'no' => $no, 'ride' => $this->ride]);

            $this->ride
                ->setParticipationsNumberYes($yes)
                ->setParticipationsNumberMaybe($maybe)
                ->setParticipationsNumberNo($no);
        });

        return $this;
    }

    protected function countParticipationsForRide(string $type): int
    {
        return $this->getParticipationRepository()->countParticipationsForRide($this->ride, $type);
    }

    protected function getParticipationRepository(): ParticipationRepository
    {
        return $this->registry->getRepository(Participation::class);
    }
}
