<?php declare(strict_types=1);

namespace App\Repository;

use App\Entity\Activity;
use App\Entity\User;
use App\Enum\ActivitySport;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Activity>
 */
class ActivityRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Activity::class);
    }

    public function existsForFile(User $user, string $fileHash): bool
    {
        return null !== $this->createQueryBuilder('a')
            ->select('a.id')
            ->where('a.user = :user')
            ->andWhere('a.fileHash = :hash')
            ->setParameter('user', $user)
            ->setParameter('hash', $fileHash)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function existsForExternalId(User $user, string $source, string $externalId): bool
    {
        return null !== $this->createQueryBuilder('a')
            ->select('a.id')
            ->where('a.user = :user')
            ->andWhere('a.source = :source')
            ->andWhere('a.externalId = :externalId')
            ->setParameter('user', $user)
            ->setParameter('source', $source)
            ->setParameter('externalId', $externalId)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Neueste zuerst; der Paginator hängt Seite und Anzahl an.
     */
    public function createListQueryBuilder(User $user, ?ActivitySport $sport = null, ?int $year = null): QueryBuilder
    {
        return $this->filtered($user, $sport, $year)->orderBy('a.startedAt', 'DESC')->addOrderBy('a.id', 'DESC');
    }

    /**
     * @return array{count: int, distance: float, movingSeconds: int, elevationGain: float}
     */
    public function totals(User $user, ?ActivitySport $sport = null, ?int $year = null): array
    {
        $row = $this->filtered($user, $sport, $year)
            ->select('COUNT(a.id) AS activities, SUM(a.distance) AS distance, SUM(a.movingSeconds) AS moving, SUM(a.elevationGain) AS elevation')
            ->getQuery()
            ->getSingleResult();

        return [
            'count' => (int) $row['activities'],
            'distance' => (float) $row['distance'],
            'movingSeconds' => (int) $row['moving'],
            'elevationGain' => (float) $row['elevation'],
        ];
    }

    /**
     * @return list<ActivitySport> Sportarten, die der Nutzer überhaupt hat, häufigste zuerst
     */
    public function findSports(User $user): array
    {
        $rows = $this->createQueryBuilder('a')
            ->select('a.sport AS sport, COUNT(a.id) AS HIDDEN activities')
            ->where('a.user = :user')
            ->setParameter('user', $user)
            ->groupBy('a.sport')
            ->orderBy('activities', 'DESC')
            ->getQuery()
            ->getArrayResult();

        return array_map(
            static fn (array $row): ActivitySport => $row['sport'] instanceof ActivitySport ? $row['sport'] : ActivitySport::from((string) $row['sport']),
            $rows,
        );
    }

    /**
     * @return array{0: int, 1: int}|null erstes und letztes Jahr mit Aktivitäten (UTC)
     */
    public function findYearRange(User $user): ?array
    {
        $row = $this->createQueryBuilder('a')
            ->select('MIN(a.startedAt) AS first, MAX(a.startedAt) AS last')
            ->where('a.user = :user')
            ->setParameter('user', $user)
            ->getQuery()
            ->getSingleResult();

        if (null === $row['first'] || null === $row['last']) {
            return null;
        }

        return [(int) substr((string) $row['first'], 0, 4), (int) substr((string) $row['last'], 0, 4)];
    }

    /**
     * Jedes Jahr vom jüngsten bis zum ältesten mit Aktivitäten, auch die dazwischen ohne:
     * die Auswahl in den Filtern und die Reihenfolge, in der eine Karte die Heatmap holt.
     *
     * @return list<int>
     */
    public function findYearsNewestFirst(User $user): array
    {
        $yearRange = $this->findYearRange($user);

        return null !== $yearRange ? range($yearRange[1], $yearRange[0]) : [];
    }

    /**
     * @return list<Activity> früheste zuerst
     */
    public function findBetween(User $user, \DateTime $from, \DateTime $until): array
    {
        return $this->createQueryBuilder('a')
            ->where('a.user = :user')
            ->andWhere('a.startedAt >= :from')
            ->andWhere('a.startedAt < :until')
            ->setParameter('user', $user)
            ->setParameter('from', $from)
            ->setParameter('until', $until)
            ->orderBy('a.startedAt', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Nur Aktivitäten mit Leistungsmesser, früheste zuerst.
     *
     * @return list<array{id: int, title: ?string, sport: ActivitySport, startedAt: \DateTime, timezone: string, powerCurve: array<int, int>}>
     */
    public function findPowerCurves(User $user, ?ActivitySport $sport = null, ?int $year = null): array
    {
        return $this->filtered($user, $sport, $year)
            ->select('a.id, a.title, a.sport, a.startedAt, a.timezone, a.powerCurve')
            ->andWhere('a.powerCurve IS NOT NULL')
            ->orderBy('a.startedAt', 'ASC')
            ->addOrderBy('a.id', 'ASC')
            ->getQuery()
            ->getArrayResult();
    }

    /**
     * Die Strecken eines Jahres (UTC) für die Heatmap; ohne GPS gibt es nichts zu zeichnen.
     *
     * @return list<array{sport: ActivitySport, startedAt: \DateTime, timezone: string, polyline: string}>
     */
    public function findHeatmapRows(User $user, int $year): array
    {
        return $this->filtered($user, null, $year)
            ->select('a.sport, a.startedAt, a.timezone, a.polyline')
            ->andWhere("a.polyline <> ''")
            ->orderBy('a.startedAt', 'ASC')
            ->addOrderBy('a.id', 'ASC')
            ->getQuery()
            ->getArrayResult();
    }

    private function filtered(User $user, ?ActivitySport $sport, ?int $year): QueryBuilder
    {
        $builder = $this->createQueryBuilder('a')
            ->where('a.user = :user')
            ->setParameter('user', $user);

        if (null !== $sport) {
            $builder->andWhere('a.sport = :sport')->setParameter('sport', $sport);
        }

        if (null !== $year) {
            $utc = new \DateTimeZone('UTC');

            $builder
                ->andWhere('a.startedAt >= :from')
                ->andWhere('a.startedAt < :until')
                ->setParameter('from', new \DateTime(sprintf('%04d-01-01 00:00:00', $year), $utc))
                ->setParameter('until', new \DateTime(sprintf('%04d-01-01 00:00:00', $year + 1), $utc));
        }

        return $builder;
    }
}
