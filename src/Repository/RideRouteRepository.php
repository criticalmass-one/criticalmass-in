<?php declare(strict_types=1);

namespace App\Repository;

use App\Entity\Ride;
use App\Entity\RideRoute;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<RideRoute>
 */
class RideRouteRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RideRoute::class);
    }

    /**
     * Der Verlauf, der für die Tour gilt: die jüngste aktive Zeile. Ob die Tour selbst
     * sichtbar ist, entscheidet, wer fragt.
     */
    public function findActiveForRide(Ride $ride): ?RideRoute
    {
        return $this->createQueryBuilder('rr')
            ->where('rr.ride = :ride')
            ->andWhere('rr.enabled = :enabled')
            ->setParameter('ride', $ride)
            ->setParameter('enabled', true)
            ->orderBy('rr.createdAt', 'DESC')
            ->addOrderBy('rr.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @return list<RideRoute>
     */
    public function findAllActiveForRide(Ride $ride): array
    {
        return $this->findBy(['ride' => $ride, 'enabled' => true]);
    }
}
