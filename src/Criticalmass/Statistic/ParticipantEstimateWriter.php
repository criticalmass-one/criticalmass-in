<?php declare(strict_types=1);

namespace App\Criticalmass\Statistic;

use App\Entity\Ride;
use App\Entity\RideEstimate;
use App\Entity\User;
use App\Event\RideEstimate\RideEstimateCreatedEvent;
use App\Event\RideEstimate\RideEstimateUpdatedEvent;
use App\Repository\RideEstimateRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Speichert die Teilnehmerschaetzung eines Kontos: je Tour hoechstens eine, eine erneute
 * Abgabe aktualisiert sie. Gemeinsamer Weg fuer Webseite, API und MCP; Schaetzungen ohne
 * Konto (Gaeste, eigene Dienste) legen weiter je eine eigene Zeile an.
 */
class ParticipantEstimateWriter
{
    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly RideEstimateRepository $repository,
        private readonly EventDispatcherInterface $eventDispatcher,
    ) {
    }

    /** @param callable(RideEstimate): mixed $fill setzt die Werte der neuen oder vorhandenen Schaetzung */
    public function write(User $user, Ride $ride, callable $fill): RideEstimate
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = $this->registry->getManager();

        [$estimate, $isNew] = $entityManager->wrapInTransaction(function (EntityManagerInterface $entityManager) use ($user, $ride, $fill): array {
            // Gleichzeitige Abgaben desselben Kontos laufen nacheinander; die zweite
            // findet dann die Schaetzung der ersten. Wie in ParticipationManager.
            $entityManager->lock($user, LockMode::PESSIMISTIC_WRITE);

            $existing = $this->repository->findParticipantEstimateByUserAndRide($user, $ride);
            $estimate = $existing ?? (new RideEstimate())->setRide($ride)->setUser($user);
            $fill($estimate);
            $entityManager->persist($estimate);

            return [$estimate, null === $existing];
        });

        if ($isNew) {
            $this->eventDispatcher->dispatch(new RideEstimateCreatedEvent($estimate), RideEstimateCreatedEvent::NAME);
        } else {
            $this->eventDispatcher->dispatch(new RideEstimateUpdatedEvent($estimate), RideEstimateUpdatedEvent::NAME);
        }

        return $estimate;
    }
}
