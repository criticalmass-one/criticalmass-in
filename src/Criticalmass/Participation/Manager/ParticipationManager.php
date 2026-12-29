<?php declare(strict_types=1);

namespace App\Criticalmass\Participation\Manager;

use App\Entity\Participation;
use App\Entity\Ride;
use App\Entity\User;
use App\Event\Participation\ParticipationCreatedEvent;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

class ParticipationManager implements ParticipationManagerInterface
{
    /** @var ManagerRegistry $registry */
    protected $registry;

    /** @var TokenStorageInterface $tokenStorage */
    protected $tokenStorage;

    /** @var EventDispatcherInterface $eventDispatcher */
    protected $eventDispatcher;

    public function __construct(ManagerRegistry $registry, TokenStorageInterface $tokenStorage, EventDispatcherInterface $eventDispatcher)
    {
        $this->registry = $registry;
        $this->tokenStorage = $tokenStorage;
        $this->eventDispatcher = $eventDispatcher;
    }

    public function participate(Ride $ride, string $status): Participation
    {
        /** @var EntityManagerInterface $em */
        $em = $this->registry->getManager();

        $participation = $em->wrapInTransaction(function (EntityManagerInterface $em) use ($ride, $status): Participation {
            // Gleichzeitige Anfragen desselben Kontos laufen nacheinander; die zweite
            // findet dann die Teilnahme der ersten, statt am Unique-Index zu scheitern.
            $em->lock($this->getUser(), LockMode::PESSIMISTIC_WRITE);

            $participation = $this->findOrCreateParticipation($ride);

            $participation
                ->setGoingYes($status === 'yes')
                ->setGoingMaybe($status === 'maybe')
                ->setGoingNo($status === 'no');

            $em->persist($participation);

            return $participation;
        });

        $this->eventDispatcher->dispatch(new ParticipationCreatedEvent($participation), ParticipationCreatedEvent::NAME);

        return $participation;
    }

    protected function findOrCreateParticipation(Ride $ride): Participation
    {
        $participation = $this->registry->getRepository(Participation::class)->findParticipationForUserAndRide($this->getUser(), $ride);

        if (!$participation) {
            $participation = new Participation();
            $participation
                ->setRide($ride)
                ->setUser($this->getUser());
        }

        return $participation;
    }

    protected function getUser(): User
    {
        /** @var User $user */
        $user = $this->tokenStorage->getToken()->getUser();

        /** @var EntityManagerInterface $em */
        $em = $this->registry->getManager();

        // Nach resetManager() (gescheiterter Import in einer Sammelaktion) kennt der neue
        // EntityManager das Konto aus dem Token nicht.
        return $em->contains($user) ? $user : ($em->find(User::class, $user->getId()) ?? $user);
    }
}
