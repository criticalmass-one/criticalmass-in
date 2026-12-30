<?php declare(strict_types=1);

namespace App\Repository;

use App\Entity\City;
use App\Entity\Ride;
use App\Entity\Track;
use App\Entity\User;
use App\Enum\PolylineResolution;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;

class TrackRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Track::class);
    }

    /** @deprecated */
    public function findTracksByRide(Ride $ride): array
    {
        $builder = $this->createQueryBuilder('t');

        // rideEstimate ist die inverse Seite eines OneToOne und wuerde sonst je Track einzeln
        // nachgeladen; user liest die Track-Liste fuer den Benutzernamen
        $builder
            ->select('t', 'u', 're')
            ->leftJoin('t.user', 'u')
            ->leftJoin('t.rideEstimate', 're')
            ->where($builder->expr()->eq('t.ride', ':ride'))
            ->setParameter('ride', $ride)
            ->andWhere($builder->expr()->eq('t.enabled', ':enabled'))
            ->setParameter('enabled', true)
            ->andWhere($builder->expr()->eq('t.deleted', ':deleted'))
            ->setParameter('deleted', false)
            ->addOrderBy('t.startDateTime', 'ASC');

        $query = $builder->getQuery();

        $result = $query->getResult();

        return $result;
    }

    /**
     * Ein Track, wie ihn jeder sehen darf: gesperrte und geloeschte gelten als
     * nicht vorhanden. Fuer alles, was ohne Berechtigungspruefung nach aussen geht.
     */
    public function findPublicById(int $id): ?Track
    {
        return $this->findOneBy(['id' => $id, 'enabled' => true, 'deleted' => false]);
    }

    /**
     * Alle sichtbaren Tracks eines Nutzers zu einer Tour.
     *
     * @return list<Track>
     */
    public function findVisibleByUserAndRide(User $user, Ride $ride): array
    {
        return $this->createQueryBuilder('t')
            ->where('t.ride = :ride')
            ->andWhere('t.user = :user')
            ->andWhere('t.enabled = true')
            ->andWhere('t.deleted = false')
            ->setParameter('ride', $ride)
            ->setParameter('user', $user)
            ->orderBy('t.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function findByUserAndRide(Ride $ride, ?User $user): ?Track
    {
        // Ohne Konto laesst sich ein Foto keinem Track mehr zuordnen.
        if (null === $user) {
            return null;
        }

        $builder = $this->createQueryBuilder('t');

        $builder->select('t')
            ->where($builder->expr()->eq('t.ride', ':ride'))
            ->setParameter('ride', $ride)
            ->andWhere($builder->expr()->eq('t.user', ':user'))
            ->setParameter('user', $user)
            ->andWhere($builder->expr()->eq('t.enabled', ':enabled'))
            ->setParameter('enabled', true)
            ->andWhere($builder->expr()->eq('t.deleted', ':deleted'))
            ->setParameter('deleted', false)
            ->orderBy('t.creationDateTime', 'DESC')
            ->setMaxResults(1);

        $query = $builder->getQuery();

        $result = $query->getOneOrNullResult();

        return $result;
    }

    public function findForTimelineRideTrackCollector(?\DateTime $startDateTime = null, ?\DateTime $endDateTime = null, ?int $limit = null): array
    {
        $builder = $this->createQueryBuilder('t');

        $builder
            ->select('t')
            // Tour samt Stadt und Benutzer liest jedes Timeline-Item. rideEstimate ist die
            // inverse Seite eines OneToOne und wuerde sonst je Track einzeln nachgeladen.
            ->leftJoin('t.ride', 'r')
            ->addSelect('r')
            ->leftJoin('r.city', 'c')
            ->addSelect('c')
            ->leftJoin('t.user', 'u')
            ->addSelect('u')
            ->leftJoin('t.rideEstimate', 're')
            ->addSelect('re')
            ->where($builder->expr()->isNotNull('t.ride'))
            ->andWhere($builder->expr()->isNotNull('t.user'))
            ->andWhere($builder->expr()->eq('t.enabled', ':enabled'))
            ->setParameter('enabled', true)
            ->andWhere($builder->expr()->eq('t.deleted', ':deleted'))
            ->setParameter('deleted', false)
            ->andWhere('SIZE(t.trackPolylines) > 0')
            // Abgeschaltete Staedte sind verborgen.
            ->andWhere('c.enabled IS NULL OR c.enabled = true');

        if ($startDateTime) {
            $builder
                ->andWhere($builder->expr()->gte('t.creationDateTime', ':startDateTime'))
                ->setParameter('startDateTime', $startDateTime);
        }

        if ($endDateTime) {
            $builder
                ->andWhere($builder->expr()->lte('t.creationDateTime', ':endDateTime'))
                ->setParameter('endDateTime', $endDateTime);
        }

        if ($limit) {
            $builder->setMaxResults($limit);
        } else {
            // Polylinien nur ohne Limit mitladen: ein To-many-Fetch-Join verfaelscht setMaxResults
            $builder
                ->leftJoin('t.trackPolylines', 'tp')
                ->addSelect('tp');
        }

        $query = $builder->getQuery();

        $result = $query->getResult();

        return $result;
    }

    /**
     * Laedt die Polylinien der uebergebenen Tracks in einem Rutsch statt je
     * Track. Der Hydrator fuellt die Collections der verwalteten Tracks.
     *
     * @param array<Track> $tracks
     */
    public function prefetchPolylines(array $tracks): void
    {
        if ([] === $tracks) {
            return;
        }

        $this->createQueryBuilder('t')
            ->select('t', 'tp')
            ->leftJoin('t.trackPolylines', 'tp')
            ->where('t IN (:tracks)')
            ->setParameter('tracks', $tracks)
            ->orderBy('tp.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function countByUser(User $user): int
    {
        $builder = $this->createQueryBuilder('t');

        $builder
            ->select('COUNT(t)')
            ->andWhere($builder->expr()->eq('t.user', ':user'))
            ->andWhere($builder->expr()->eq('t.enabled', ':enabled'))
            ->andWhere($builder->expr()->eq('t.deleted', ':deleted'))
            ->setParameter('user', $user)
            ->setParameter('enabled', true)
            ->setParameter('deleted', false);

        $query = $builder->getQuery();

        return (int)$query->getSingleScalarResult();
    }

    public function findByRide(Ride $ride): array
    {
        $builder = $this->createQueryBuilder('t');

        $builder
            ->select('t')
            ->where($builder->expr()->eq('t.ride', ':ride'))
            ->setParameter('ride', $ride)
            ->andWhere($builder->expr()->eq('t.enabled', ':enabled'))
            ->setParameter('enabled', true)
            ->andWhere($builder->expr()->eq('t.deleted', ':deleted'))
            ->setParameter('deleted', false)
            ->addOrderBy('t.startDateTime', 'ASC');

        $query = $builder->getQuery();

        $result = $query->getResult();

        return $result;
    }

    /**
     * Die Linien aller sichtbaren Tracks einer Tour samt Farbe, in mittlerer
     * Aufloesung oder der naechstbesten vorhandenen.
     *
     * @return list<array{polyline: string, color: string}>
     */
    public function findMapLinesByRide(Ride $ride): array
    {
        $rows = $this->createQueryBuilder('t')
            ->select('t.id', 'p.polyline', 'u.colorRed', 'u.colorGreen', 'u.colorBlue')
            ->addSelect('CASE WHEN p.resolution = :medium THEN 0 WHEN p.resolution = :fine THEN 1 ELSE 2 END AS HIDDEN preference')
            ->join('t.trackPolylines', 'p')
            ->leftJoin('t.user', 'u')
            ->where('t.ride = :ride')
            ->andWhere('t.enabled = true')
            ->andWhere('t.deleted = false')
            ->setParameter('ride', $ride)
            ->setParameter('medium', PolylineResolution::MEDIUM->value)
            ->setParameter('fine', PolylineResolution::FINE->value)
            ->orderBy('t.startDateTime', 'ASC')
            ->addOrderBy('t.id', 'ASC')
            ->addOrderBy('preference', 'ASC')
            ->getQuery()
            ->getArrayResult();

        $lines = [];

        foreach ($rows as $row) {
            $lines[$row['id']] ??= [
                'polyline' => $row['polyline'],
                'color' => sprintf('#%02x%02x%02x', $row['colorRed'] ?? 0, $row['colorGreen'] ?? 0, $row['colorBlue'] ?? 0),
            ];
        }

        return array_values($lines);
    }

    public function findByUser(User $user, bool $enabled = true, bool $deleted = false, string $order = 'DESC'): array
    {
        $query = $this->findByUserQuery($user, $enabled, $deleted, $order);

        return $query->getResult();
    }

    public function findByUserQuery(User $user, ?bool $enabled = null, ?bool $deleted = null, string $order = 'DESC'): Query
    {
        $builder = $this->createQueryBuilder('t');

        $builder
            ->join('t.ride', 'r')
            ->where($builder->expr()->eq('t.user', ':user'))
            ->andWhere('SIZE(t.trackPolylines) > 0')
            ->setParameter('user', $user)
            ->orderBy('r.dateTime', $order);

        if ($enabled !== null) {
            $builder
                ->andWhere($builder->expr()->eq('t.enabled', ':enabled'))
                ->setParameter('enabled', $enabled);
        }

        if ($deleted !== null) {
            $builder
                ->andWhere($builder->expr()->eq('t.deleted', ':deleted'))
                ->setParameter('deleted', $deleted);
        }

        return $builder->getQuery();
    }

    /**
     * Schmale Zeilen statt Entities: Ein Nutzer hat bis zu 300 Tracks mit
     * zusammen 180.000 Punkten.
     *
     * @return list<array{rideDateTime: \DateTime|null, startDateTime: \DateTime|null, city: string|null, timezone: string|null, polyline?: string}>
     */
    public function findHeatmapRows(User $user, bool $withPolyline): array
    {
        $builder = $this->createQueryBuilder('t')
            ->select('r.dateTime AS rideDateTime', 't.startDateTime', 'c.city', 'c.timezone')
            ->join('t.trackPolylines', 'tp', 'WITH', 'tp.resolution = :resolution')
            ->leftJoin('t.ride', 'r')
            ->leftJoin('r.city', 'c')
            ->where('t.user = :user')
            ->andWhere('t.enabled = true')
            ->andWhere('t.deleted = false')
            // Leere Polylinien gibt es im Bestand (seit 02/2026 1.041 Stueck);
            // sie zeichnen nichts und duerfen deshalb auch nicht mitzaehlen.
            ->andWhere("tp.polyline <> ''")
            ->setParameter('user', $user)
            ->setParameter('resolution', PolylineResolution::MEDIUM->value)
            ->orderBy('t.id', 'ASC');

        if ($withPolyline) {
            $builder->addSelect('tp.polyline');
        }

        return $builder->getQuery()->getArrayResult();
    }

    public function countByCity(City $city): int
    {
        $builder = $this->createQueryBuilder('t');

        $builder->select('COUNT(t)')
            ->join('t.ride', 'r')
            ->where($builder->expr()->eq('r.city', ':city'))
            ->setParameter('city', $city)
            ->andWhere($builder->expr()->eq('t.enabled', ':enabled'))
            ->setParameter('enabled', true)
            ->andWhere($builder->expr()->eq('t.deleted', ':deleted'))
            ->setParameter('deleted', false);

        return (int)$builder->getQuery()->getSingleScalarResult();
    }

    /**
     * Tracks mit Konto, in denen noch die fruehere Kopie des Benutzernamens steht.
     */
    public function countStoredUsernames(): int
    {
        return (int) $this->getEntityManager()
            ->createQuery('SELECT COUNT(t.id) FROM App\Entity\Track t WHERE t.username IS NOT NULL AND t.user IS NOT NULL')
            ->getSingleScalarResult();
    }

    /**
     * Tracks ohne Konto: Hier ist die Kopie die einzige Angabe zum Urheber.
     */
    public function countStoredUsernamesWithoutAccount(): int
    {
        return (int) $this->getEntityManager()
            ->createQuery('SELECT COUNT(t.id) FROM App\Entity\Track t WHERE t.username IS NOT NULL AND t.user IS NULL')
            ->getSingleScalarResult();
    }

    /**
     * Laesst Tracks ohne Konto aus, siehe countStoredUsernamesWithoutAccount().
     */
    public function clearStoredUsernames(): int
    {
        return (int) $this->getEntityManager()
            ->createQuery('UPDATE App\Entity\Track t SET t.username = NULL WHERE t.username IS NOT NULL AND t.user IS NOT NULL')
            ->execute();
    }

    public function findByCity(City $city, string $order = 'ASC'): array
    {
        $query = $this->findByCityQuery($city, $order);

        return $query->getResult();
    }

    public function findByCityQuery(City $city, string $order = 'ASC'): Query
    {
        $builder = $this->createQueryBuilder('t');

        $builder->select('t')
            ->join('t.ride', 'r')
            // Ride + Stadt eager laden: Templates dereferenzieren track.ride.city
            // → sonst N+1 je Track.
            ->addSelect('r', 'c', 'mainSlug')
            ->leftJoin('r.city', 'c')
            ->leftJoin('c.mainSlug', 'mainSlug')
            ->where($builder->expr()->eq('r.city', ':city'))
            ->setParameter('city', $city)
            ->andWhere($builder->expr()->eq('t.enabled', ':enabled'))
            ->setParameter('enabled', true)
            ->andWhere($builder->expr()->eq('t.deleted', ':deleted'))
            ->setParameter('deleted', false)
            ->orderBy('r.dateTime', $order);

        return $builder->getQuery();
    }

    /** Ob ein anderer, nicht geloeschter Track dieselbe Datei benutzt. */
    public function isTrackFileUsedByOtherTracks(Track $track): bool
    {
        return 0 < (int) $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->where('t.trackFilename = :filename')
            ->andWhere('t.id != :id')
            ->andWhere('t.deleted = false OR t.deleted IS NULL')
            ->setParameter('filename', $track->getTrackFilename())
            ->setParameter('id', $track->getId())
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Tracks, deren Frist abgelaufen ist und deren Datei noch liegt (#1713). Der zweite
     * Teil der Bedingung ist eine Sicherung: ein sichtbarer Track nie.
     *
     * @return list<int>
     */
    public function findIdsRemovedBefore(\DateTime $removedBefore, bool $deleted): array
    {
        return array_map(intval(...), $this->createQueryBuilder('t')
            ->select('t.id')
            ->where('t.removedAt < :removedBefore')
            ->andWhere('t.purgedAt IS NULL')
            ->andWhere($deleted ? 't.deleted = true' : '(t.deleted = false OR t.deleted IS NULL) AND t.enabled = false')
            ->setParameter('removedBefore', $removedBefore)
            ->orderBy('t.id', 'ASC')
            ->getQuery()
            ->getSingleColumnResult());
    }

    /** Unsichtbare Tracks ohne Zeitpunkt, etwa ersetzte Strava-Tracks; sie behalten ihre Datei. */
    public function countHiddenWithoutRemovalTime(): int
    {
        return (int) $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->where('t.removedAt IS NULL')
            ->andWhere('t.purgedAt IS NULL')
            ->andWhere('t.deleted = true OR t.enabled = false')
            ->getQuery()
            ->getSingleScalarResult();
    }
}
