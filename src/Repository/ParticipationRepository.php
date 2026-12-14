<?php declare(strict_types=1);

namespace App\Repository;

use App\Entity\Participation;
use App\Entity\Ride;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class ParticipationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Participation::class);
    }

    public function findParticipationForUserAndRide(User $user, Ride $ride): ?Participation
    {
        $builder = $this->createQueryBuilder('p');

        $builder
            ->select('p')
            ->where($builder->expr()->eq('p.user', ':user'))
            ->setParameter('user', $user)
            ->andWhere($builder->expr()->eq('p.ride', ':ride'))
            ->setParameter('ride', $ride)
            ->setMaxResults(1);

        $query = $builder->getQuery();

        return $query->getOneOrNullResult();
    }

    /**
     * Die Touren aus der Liste, bei denen der Nutzer seine Teilnahme zugesagt hat.
     *
     * @param list<Ride> $rides
     * @return list<Ride>
     */
    public function findRidesAttendedBy(User $user, array $rides): array
    {
        if ([] === $rides) {
            return [];
        }

        $participations = $this->createQueryBuilder('p')
            ->addSelect('r')
            ->join('p.ride', 'r')
            ->where('p.ride IN (:rides)')
            ->andWhere('p.user = :user')
            ->andWhere('p.goingYes = true')
            ->setParameter('rides', $rides)
            ->setParameter('user', $user)
            ->getQuery()
            ->getResult();

        $found = [];

        foreach ($participations as $participation) {
            $found[(int) $participation->getRide()->getId()] = $participation->getRide();
        }

        return array_values($found);
    }

    public function countParticipationsForRide(Ride $ride, string $status): int
    {
        if ($status === 'yes') {
            $goingYes = true;
        } else {
            $goingYes = false;
        }

        if ($status === 'maybe') {
            $goingMaybe = true;
        } else {
            $goingMaybe = false;
        }

        if ($status === 'no') {
            $goingNo = true;
        } else {
            $goingNo = false;
        }

        $builder = $this->createQueryBuilder('p');

        $builder
            ->select('COUNT(p)')
            ->where($builder->expr()->eq('p.ride', ':ride'))
            ->setParameter('ride', $ride)
            ->andWhere($builder->expr()->eq('p.goingYes', ':goingYes'))
            ->setParameter('goingYes', $goingYes)
            ->andWhere($builder->expr()->eq('p.goingMaybe', ':goingMaybe'))
            ->setParameter('goingMaybe', $goingMaybe)
            ->andWhere($builder->expr()->eq('p.goingNo', ':goingNo'))
            ->setParameter('goingNo', $goingNo)
            ->setMaxResults(1);

        $query = $builder->getQuery();

        return (int) $query->getSingleScalarResult();
    }

    public function countByUser(User $user): int
    {
        $builder = $this->createQueryBuilder('p');

        $builder
            ->select('COUNT(p)')
            ->where($builder->expr()->eq('p.user', ':user'))
            ->setParameter('user', $user)
            // Als Parameter binden, nicht als Literal: Doctrine schreibt ein
            // literales true in DQL als 1, und PostgreSQL kennt keinen
            // Vergleich zwischen boolean und integer.
            ->andWhere($builder->expr()->eq('p.goingYes', ':goingYes'))
            ->setParameter('goingYes', true);

        $query = $builder->getQuery();

        return (int) $query->getSingleScalarResult();
    }

    public function findByUser(User $user, bool $yes = false, bool $maybe = false, bool $no = false): array
    {
        $builder = $this->createQueryBuilder('p');

        $builder
            ->join('p.ride', 'r')
            // Ride + Stadt (+ Haupt-Slug) eager laden: die Profilseite rendert je
            // Teilnahme participation.ride.city.city / object_path → sonst N+1.
            ->addSelect('r', 'c', 'mainSlug')
            ->leftJoin('r.city', 'c')
            ->leftJoin('c.mainSlug', 'mainSlug')
            ->where($builder->expr()->eq('p.user', ':user'))
            ->setParameter('user', $user)
            ->orderBy('r.dateTime', 'DESC');

        // Der zweite Wert von expr()->eq() ist ein DQL-Bruchstueck, kein Wert:
        // ein PHP-true wurde dabei zur Zeichenkette "1", und die Abfrage fragte
        // "goingYes = 1". MySQL nahm das hin, PostgreSQL nicht --
        // SQLSTATE[42883], "operator does not exist: boolean = integer". Seit
        // dem Umzug am 05.09.2026 endete /profile/participation/list damit im
        // 500er. Ein benannter Parameter traegt den Typ mit, so wie es die
        // uebrigen Methoden dieser Klasse ohnehin halten.
        if ($yes) {
            $builder
                ->andWhere($builder->expr()->eq('p.goingYes', ':goingYes'))
                ->setParameter('goingYes', true);
        }

        if ($maybe) {
            $builder
                ->andWhere($builder->expr()->eq('p.goingMaybe', ':goingMaybe'))
                ->setParameter('goingMaybe', true);
        }

        if ($no) {
            $builder
                ->andWhere($builder->expr()->eq('p.goingNo', ':goingNo'))
                ->setParameter('goingNo', true);
        }

        $query = $builder->getQuery();

        return $query->getResult();
    }
}

