<?php declare(strict_types=1);

namespace App\Repository;

use App\Entity\Ride;
use App\Entity\RideEstimate;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class RideEstimateRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RideEstimate::class);
    }

    public function findForTimelineRideParticipationEstimateCollector(
        ?\DateTime $startDateTime = null,
        ?\DateTime $endDateTime = null,
        ?int $limit = null
    ): array {
        $builder = $this->createQueryBuilder('e');

        $builder
            ->select('e')
            // Tour samt Stadt und Benutzer liest jedes Timeline-Item
            ->leftJoin('e.ride', 'r')
            ->addSelect('r')
            ->leftJoin('r.city', 'c')
            ->addSelect('c')
            ->leftJoin('e.user', 'u')
            ->addSelect('u')
            ->where($builder->expr()->isNull('e.track'))
            ->andWhere($builder->expr()->isNull('e.estimatedDistance'))
            ->andWhere($builder->expr()->isNull('e.estimatedDuration'))
            ->andWhere($builder->expr()->isNotNull('e.user'))
            ->andWhere($builder->expr()->isNotNull('e.estimatedParticipants'))
            // Abgeschaltete Staedte sind verborgen.
            ->andWhere('c.enabled IS NULL OR c.enabled = true')
            ->addOrderBy('e.dateTime', 'DESC');

        if ($startDateTime) {
            $builder
                ->andWhere($builder->expr()->gte('e.dateTime', ':startDateTime'))
                ->setParameter('startDateTime', $startDateTime);

        }

        if ($endDateTime) {
            $builder
                ->andWhere($builder->expr()->lte('e.dateTime', ':endDateTime'))
                ->setParameter('endDateTime', $endDateTime);
        }

        if ($limit) {
            $builder->setMaxResults($limit);
        }


        $query = $builder->getQuery();

        $result = $query->getResult();

        return $result;
    }

    /** @return list<RideEstimate> */
    public function findEstimatesByRide(Ride $ride): array
    {
        $builder = $this->createQueryBuilder('e');

        // user gleich mitladen, die Schaetzungsliste zeigt den Benutzernamen; LEFT, weil anonyme Schaetzungen keinen haben
        $builder
            ->select('e', 'u')
            ->leftJoin('e.user', 'u')
            ->where($builder->expr()->eq('e.ride', ':ride'))
            ->andWhere($builder->expr()->isNotNull('e.estimatedParticipants'))
            ->setParameter('ride', $ride)
            ->addOrderBy('e.createdAt', 'DESC');

        return $builder->getQuery()->getResult();
    }

    /**
     * Liefert die eigene Teilnehmerschaetzung eines Benutzers fuer eine Tour.
     *
     * Schaetzungen aus Tracks (track, estimatedDistance, estimatedDuration) gehoeren
     * demselben Benutzer und derselben Tour, sind aber keine Teilnehmerschaetzung und
     * duerfen hier nie getroffen werden. Bei Altbestand mit mehreren Zeilen gewinnt
     * die juengste.
     */
    public function findParticipantEstimateByUserAndRide(User $user, Ride $ride): ?RideEstimate
    {
        $builder = $this->createQueryBuilder('e');

        $builder
            ->where($builder->expr()->eq('e.ride', ':ride'))
            ->andWhere($builder->expr()->eq('e.user', ':user'))
            ->andWhere($builder->expr()->isNull('e.track'))
            ->andWhere($builder->expr()->isNull('e.estimatedDistance'))
            ->andWhere($builder->expr()->isNull('e.estimatedDuration'))
            ->andWhere($builder->expr()->isNotNull('e.estimatedParticipants'))
            ->setParameter('ride', $ride)
            ->setParameter('user', $user)
            ->addOrderBy('e.createdAt', 'DESC')
            ->addOrderBy('e.id', 'DESC')
            ->setMaxResults(1);

        return $builder->getQuery()->getOneOrNullResult();
    }

    public function findByRideAndParticipants(Ride $ride, int $estimatedParticipants): ?RideEstimate
    {
        $qb = $this->createQueryBuilder('e');

        $qb->where($qb->expr()->eq('e.ride', ':ride'))
            ->andWhere($qb->expr()->eq('e.estimatedParticipants', ':estimatedParticipants'))
            ->setParameter('estimatedParticipants', $estimatedParticipants)
            ->setParameter('ride', $ride)
            ->setMaxResults(1);

        $query = $qb->getQuery();

        return $query->getOneOrNullResult();
    }
}
