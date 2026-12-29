<?php declare(strict_types=1);

namespace App\Repository;

use App\Entity\Ride;
use App\Entity\RideRoute;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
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

    /**
     * Deaktivierte, noch nicht geleerte Verläufe der Tour, die dieses Konto gesetzt hat.
     *
     * @return list<RideRoute>
     */
    public function findDisabledCoursesOfUser(Ride $ride, User $user): array
    {
        return $this->createQueryBuilder('rr')
            ->where('rr.ride = :ride')
            ->andWhere('rr.user = :user')
            ->andWhere('rr.enabled = :enabled')
            ->andWhere("rr.polyline <> ''")
            ->setParameter('ride', $ride)
            ->setParameter('user', $user)
            ->setParameter('enabled', false)
            ->getQuery()
            ->getResult();
    }

    public function countCoursesDisabledBefore(\DateTime $disabledBefore): int
    {
        return (int) $this->coursesDisabledBefore($disabledBefore)
            ->select('COUNT(rr.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Leert Verlauf und Höhen; die Zeilen bleiben stehen.
     */
    public function clearCoursesDisabledBefore(\DateTime $disabledBefore): int
    {
        return (int) $this->coursesDisabledBefore($disabledBefore)
            ->update()
            ->set('rr.polyline', "''")
            ->set('rr.elevations', 'NULL')
            ->getQuery()
            ->execute();
    }

    /**
     * Zeilen aus der Zeit vor `disabledAt` kennen ihren Zeitpunkt nicht; für sie zählt,
     * wann sie angelegt wurden.
     */
    private function coursesDisabledBefore(\DateTime $disabledBefore): QueryBuilder
    {
        return $this->createQueryBuilder('rr')
            ->where('rr.enabled = :enabled')
            ->andWhere('COALESCE(rr.disabledAt, rr.createdAt) < :disabledBefore')
            ->andWhere("rr.polyline <> ''")
            ->setParameter('enabled', false)
            ->setParameter('disabledBefore', $disabledBefore);
    }
}
