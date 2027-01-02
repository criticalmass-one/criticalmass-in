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
     *
     * Die Tour wird dabei frisch geladen, sonst liesse Doctrine eine inzwischen geaenderte
     * Zeile stehen. Nur einmal schreiben: Beim zweiten UPDATE derselben Zeile prueft PostgreSQL
     * die Fremdschluessel neu und sperrt das Konto der Tour nach der Tour, waehrend
     * ParticipationManager in umgekehrter Reihenfolge sperrt (Deadlock).
     */
    public function calculate(): RideParticipationCalculator
    {
        /** @var EntityManagerInterface $em */
        $em = $this->registry->getManager();

        $em->wrapInTransaction(function (EntityManagerInterface $em): void {
            $em->refresh($this->ride, LockMode::PESSIMISTIC_WRITE);

            $this->ride
                ->setParticipationsNumberYes($this->countParticipationsForRide('yes'))
                ->setParticipationsNumberMaybe($this->countParticipationsForRide('maybe'))
                ->setParticipationsNumberNo($this->countParticipationsForRide('no'));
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
