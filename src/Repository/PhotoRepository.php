<?php declare(strict_types=1);

namespace App\Repository;

use App\Criticalmass\Visibility\ContentPlace;
use App\Entity\City;
use App\Entity\Photo;
use App\Entity\Post;
use App\Entity\Ride;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

class PhotoRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Photo::class);
    }

    /**
     * Je Tour, zu der die Person Fotos beigesteuert hat, die Tour und die Anzahl.
     *
     * Frueher stand in der Auswahl ein beliebiges Foto der Gruppe: MySQL sucht
     * sich dann stillschweigend eine Zeile aus, PostgreSQL lehnt die Abfrage ab,
     * weil die Spalten weder gruppiert noch aggregiert sind. Gebraucht wurde
     * ohnehin nur die Tour dahinter.
     *
     * Die Abfrage geht deshalb von Ride aus statt von Photo — eine verbundene
     * Kennung auszuwaehlen, ohne ihre Wurzel mitzunehmen, ist in DQL selbst
     * schon ein Fehler.
     *
     * @return list<array{0: Ride, 1: int}>
     */
    public function findRidesWithPhotoCounterByUser(User $user): array
    {
        $builder = $this->getEntityManager()->createQueryBuilder();

        $rows = $builder
            ->select('ride.id AS rideId')
            ->addSelect('COUNT(photo.id) AS photoCount')
            ->from(Ride::class, 'ride')
            ->innerJoin('ride.photos', 'photo')
            ->where($builder->expr()->eq('photo.deleted', ':deleted'))
            ->setParameter('deleted', false)
            ->andWhere($builder->expr()->eq('photo.user', ':user'))
            ->setParameter('user', $user)
            ->groupBy('ride.id')
            ->addGroupBy('ride.dateTime')
            ->orderBy('ride.dateTime', 'DESC')
            ->getQuery()
            ->getResult();

        return $this->ridesForCountedRows($rows);
    }

    /**
     * Laedt die Touren zu einer gruppierten Zaehlung nach und behaelt deren
     * Reihenfolge bei. Die Stadt kommt mit, damit die Anzeige nicht je Zeile
     * nachfragen muss.
     *
     * @param list<array{rideId: int, photoCount: int|string}> $rows
     * @return list<array{0: Ride, 1: int}>
     */
    private function ridesForCountedRows(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $rides = $this->getEntityManager()->createQueryBuilder()
            ->select('ride')
            ->addSelect('city')
            ->from(Ride::class, 'ride')
            ->innerJoin('ride.city', 'city')
            ->where('ride.id IN (:ids)')
            ->setParameter('ids', array_column($rows, 'rideId'))
            ->getQuery()
            ->getResult();

        $byId = [];

        foreach ($rides as $ride) {
            $byId[$ride->getId()] = $ride;
        }

        $result = [];

        foreach ($rows as $row) {
            $ride = $byId[$row['rideId']] ?? null;

            if ($ride instanceof Ride) {
                $result[] = [$ride, (int) $row['photoCount']];
            }
        }

        return $result;
    }

    public function findPhotosWithoutExifData(?int $limit = null, ?int $offset = null, bool $fetchExistingData = false): array
    {
        $builder = $this->createQueryBuilder('p');

        $builder
            ->select('p')
            ->orderBy('p.exifCreationDate', 'desc');

        if (!$fetchExistingData) {
            $builder
                ->where($builder->expr()->isNull('p.exifExposure'))
                ->andWhere($builder->expr()->isNull('p.exifAperture'))
                ->andWhere($builder->expr()->isNull('p.exifIso'))
                ->andWhere($builder->expr()->isNull('p.exifFocalLength'))
                ->andWhere($builder->expr()->isNull('p.exifCamera'));
        }

        if ($limit) {
            $builder->setMaxResults($limit);
        }

        if ($offset) {
            $builder->setFirstResult($offset);
        }

        $query = $builder->getQuery();

        return $query->getResult();
    }

    public function findPhotosWithoutExportData(?int $limit = null, ?int $offset = null, bool $fetchExistingData = false): array
    {
        $builder = $this->createQueryBuilder('p');

        $builder
            ->select('p')
            ->orderBy('p.exifCreationDate', 'desc');

        if (!$fetchExistingData) {
            $builder->where($builder->expr()->isNull('p.imageGoogleCloudHash'));
        }

        if ($limit) {
            $builder->setMaxResults($limit);
        }

        if ($offset) {
            $builder->setFirstResult($offset);
        }

        $query = $builder->getQuery();

        return $query->getResult();
    }

    /**
     * Touren einer Stadt mit der Anzahl ihrer Fotos.
     *
     * Wie bei findRidesWithPhotoCounterByUser geht die Abfrage von Ride aus:
     * Vorher wurde ein beliebiges Foto der Gruppe ausgewaehlt, was PostgreSQL
     * ablehnt. Die Rueckgabeform bleibt unveraendert.
     *
     * @deprecated
     *
     * @return array{rides: array<string, Ride>, counter: array<string, int>}
     */
    public function findRidesWithPhotoCounter(?City $city = null): array
    {
        $builder = $this->getEntityManager()->createQueryBuilder();

        $builder
            ->select('ride.id AS rideId')
            ->addSelect('COUNT(photo.id) AS photoCount')
            ->from(Ride::class, 'ride')
            ->innerJoin('ride.photos', 'photo')
            ->where($builder->expr()->eq('photo.deleted', ':deleted'))
            ->setParameter('deleted', false)
            ->andWhere($builder->expr()->eq('photo.enabled', ':enabled'))
            ->setParameter('enabled', true);

        if ($city) {
            $builder
                ->andWhere($builder->expr()->eq('photo.city', ':city'))
                ->setParameter('city', $city);
        } else {
            $builder->andWhere(ContentPlace::openCondition(Photo::class, 'photo'));
        }

        $builder
            ->groupBy('ride.id')
            ->addGroupBy('ride.dateTime')
            ->orderBy('ride.dateTime', 'DESC');

        $rides = [];
        $counter = [];

        foreach ($this->ridesForCountedRows($builder->getQuery()->getResult()) as [$ride, $anzahl]) {
            $key = ($ride->getDateTime()?->format('Y-m-d') ?? '0000-00-00') . '_' . $ride->getId();

            $rides[$key] = $ride;
            $counter[$key] = $anzahl;
        }

        return [
            'rides' => $rides,
            'counter' => $counter,
        ];
    }

    /**
     * Beschraenkt eine Abfrage auf das, was sich auch anzeigen laesst.
     *
     * In der Fototabelle stecken 17 Zeilen, die kein Bild sind: Videos aus
     * einem frueheren Upload und vier leere Dateien. Liip kann daraus keine
     * Miniaturansicht bauen und wirft stattdessen, was jeden Abruf einer
     * solchen Vorschau in einem 500er enden laesst.
     *
     * Version20260906100000 nimmt den Bestand aus dem Verkehr; dieser Riegel
     * sorgt dafuer, dass so etwas gar nicht erst wieder in einer Galerie
     * landet. Ein fehlender Typ zaehlt als Bild — er ist bei alten Zeilen
     * schlicht nie gesetzt worden.
     */
    private function nurAnzeigbareBilder(QueryBuilder $builder): QueryBuilder
    {
        return $builder->andWhere($builder->expr()->orX(
            $builder->expr()->isNull('p.imageMimeType'),
            $builder->expr()->like('p.imageMimeType', $builder->expr()->literal('image/%'))
        ));
    }

    /**
     * Schliesst Fotos aus Touren mit eingeschraenktem Fotozugriff aus
     * (Ride::$restrictedPhotoAccess). Fuer alle Ausgaben, die fuer jeden gleich
     * sind und Vorschaubilder zeigen — Startseite, Stadtseite, Timeline,
     * Jahresrueckblick, API (F27).
     */
    public static function excludeRestrictedRides(QueryBuilder $builder, string $rideAlias): QueryBuilder
    {
        return $builder->andWhere(sprintf(
            '%1$s.id IS NULL OR %1$s.restrictedPhotoAccess = false OR %1$s.restrictedPhotoAccess IS NULL',
            $rideAlias,
        ));
    }

    /**
     * Die öffentlich sichtbaren Fotos einer Tour. Deaktivierte bleiben draußen —
     * die Einzelansicht verweigert sie ohnehin (#1585); fürs Verwalten gibt es
     * buildQueryPhotosByUserAndRide().
     */
    public function buildQueryPhotosByRide(Ride $ride): QueryBuilder
    {
        $builder = $this->createQueryBuilder('p');

        $builder->select('p', 'u')
            // Ob das Foto vor Gaesten verschwimmt, haengt an der Person.
            ->leftJoin('p.user', 'u')
            ->where($builder->expr()->eq('p.ride', ':ride'))
            ->setParameter('ride', $ride)
            ->andWhere($builder->expr()->eq('p.enabled', ':enabled'))
            ->setParameter('enabled', true)
            ->andWhere($builder->expr()->eq('p.deleted', ':deleted'))
            ->setParameter('deleted', false)
            ->addOrderBy('p.exifCreationDate', 'ASC');

        return $this->nurAnzeigbareBilder($builder);
    }

    public function findPhotosByRide(Ride $ride): array
    {
        $builder = $this->buildQueryPhotosByRide($ride);

        return $builder->getQuery()->getResult();
    }

    /**
     * @return list<array{latitude: float, longitude: float}>
     */
    public function findMapPositionsByRide(Ride $ride): array
    {
        return $this->buildQueryPhotosByRide($ride)
            ->select('p.latitude', 'p.longitude')
            ->andWhere('p.latitude IS NOT NULL')
            ->andWhere('p.longitude IS NOT NULL')
            ->getQuery()
            ->getArrayResult();
    }

    /**
     * Zaehlt genau die Fotos, die findPhotosByRide() liefern wuerde, ohne sie zu hydrieren.
     */
    public function countDisplayedPhotosByRide(Ride $ride): int
    {
        $builder = $this->buildQueryPhotosByRide($ride);

        // PostgreSQL lehnt ein ORDER BY auf exifCreationDate neben dem Aggregat ab
        $builder
            ->select('COUNT(p.id)')
            ->resetDQLPart('orderBy');

        return (int) $builder->getQuery()->getSingleScalarResult();
    }

    public function countPhotosByRide(Ride $ride): int
    {
        $builder = $this->createQueryBuilder('p');

        $builder
            ->select('COUNT(p)')
            ->where($builder->expr()->eq('p.ride', ':ride'))
            ->setParameter('ride', $ride)
            ->andWhere($builder->expr()->eq('p.enabled', ':enabled'))
            ->setParameter('enabled', true)
            ->andWhere($builder->expr()->eq('p.deleted', ':deleted'))
            ->setParameter('deleted', false);

        $query = $builder->getQuery();

        return (int) $query->getSingleScalarResult();
    }

    public function buildQueryPhotosByUserAndRide(User $user, Ride $ride): Query
    {
        $builder = $this->createQueryBuilder('p');

        $builder->select('p')
        ->where($builder->expr()->eq('p.ride', ':ride'))
        ->setParameter('ride', $ride)
        ->andWhere($builder->expr()->eq('p.user', ':user'))
        ->setParameter('user', $user)
        ->andWhere($builder->expr()->eq('p.deleted', ':deleted'))
        ->setParameter('deleted', false)
        ->addOrderBy('p.exifCreationDate', 'ASC');

        return $this->nurAnzeigbareBilder($builder)->getQuery();
    }

    /**
     * Alle Fotos eines Kontos zu einer Tour, die eine Position tragen, auch ausgeblendete.
     *
     * @return list<Photo>
     */
    public function findPositionedByUserAndRide(User $user, Ride $ride): array
    {
        return $this->createQueryBuilder('p')
            ->where('p.ride = :ride')
            ->andWhere('p.user = :user')
            ->andWhere('p.latitude IS NOT NULL')
            ->andWhere('p.longitude IS NOT NULL')
            ->setParameter('ride', $ride)
            ->setParameter('user', $user)
            ->orderBy('p.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function findPhotosByUserAndRide(User $user, Ride $ride): array
    {
        $query = $this->buildQueryPhotosByUserAndRide($user, $ride);

        return $query->getResult();
    }

    /**
     * Alle weder deaktivierten noch geloeschten Fotos einer Stadt, zugeordnet wie in ContentPlace.
     *
     * @return iterable<Photo>
     */
    public function iterateReleasedByCity(City $city): iterable
    {
        return $this->createQueryBuilder('p')
            ->addSelect('r')
            ->leftJoin('p.ride', 'r')
            ->where('p.enabled = true')
            ->andWhere('p.deleted = false')
            ->andWhere('r.city = :city OR (p.ride IS NULL AND p.city = :city)')
            ->setParameter('city', $city)
            ->getQuery()
            ->toIterable();
    }

    public function findSomePhotos(int $limit = 16, ?City $city = null): array
    {
        // Zwei Schritte: erst die zufaelligen IDs ohne Joins, dann nur diese
        // Fotos samt Tour, Stadt und Hauptslug. Ein ORDER BY RANDOM() ueber die
        // gejointe Menge muesste alle Fotos mit Tour und Stadt verbinden, bevor
        // es die wenigen herausgreift — das war doppelt so langsam wie vorher.
        // Ohne die Joins laedt dagegen jede Foto-URL Tour und Stadt einzeln, und jede
        // Bildadresse die Person (Photo::isBlurredForGuests()).
        $builder = $this->createQueryBuilder('p');

        $builder
            ->select('p.id')
            ->addSelect('RAND() as HIDDEN rand')
            ->where($builder->expr()->eq('p.enabled', ':enabled'))
            ->setParameter('enabled', true)
            ->andWhere($builder->expr()->eq('p.deleted', ':deleted'))
            ->setParameter('deleted', false)
            ->leftJoin('p.ride', 'r');

        $this->nurAnzeigbareBilder($builder);
        self::excludeRestrictedRides($builder, 'r');

        if ($city) {
            $builder
                ->andWhere($builder->expr()->eq('r.city', ':city'))
                ->setParameter('city', $city);
        } else {
            $builder->andWhere(ContentPlace::openCondition(Photo::class, 'p'));
        }

        $builder
            ->addOrderBy('rand')
            ->setMaxResults($limit);

        $ids = array_map('intval', array_column($builder->getQuery()->getScalarResult(), 'id'));

        if ([] === $ids) {
            return [];
        }

        $photos = $this->createQueryBuilder('p')
            ->select('p', 'r', 'rc', 'rcs', 'pc', 'pcs', 'u')
            ->leftJoin('p.user', 'u')
            ->leftJoin('p.ride', 'r')
            ->leftJoin('r.city', 'rc')
            ->leftJoin('rc.mainSlug', 'rcs')
            ->leftJoin('p.city', 'pc')
            ->leftJoin('pc.mainSlug', 'pcs')
            ->where('p.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();

        $photosById = [];

        foreach ($photos as $photo) {
            $photosById[$photo->getId()] = $photo;
        }

        // In der zufaelligen Reihenfolge aus dem ersten Schritt zurueckgeben.
        return array_values(array_filter(array_map(
            static fn (int $id): ?Photo => $photosById[$id] ?? null,
            $ids,
        )));
    }

    /**
     * Ein Foto fuer die Fotoseite, mit Stadt samt Hauptslug, Tour und Person.
     *
     * Seite und Controller greifen auf alle drei zu; ueber find() kaeme jede
     * als eigener Proxy-Abruf nach. Der Hauptslug muss ausdruecklich mit,
     * sonst laedt das EAGER-Mapping ihn in einer weiteren Abfrage.
     */
    /**
     * Deaktivierte und gelöschte Fotos für die Admin-Übersicht, neueste Änderung zuerst.
     *
     * @param ?string $status 'deaktiviert', 'geloescht' oder null für beide
     */
    public function buildQueryHiddenPhotos(?string $status): QueryBuilder
    {
        $builder = $this->createQueryBuilder('p')
            ->addSelect('r', 'c', 'u')
            ->leftJoin('p.ride', 'r')
            ->leftJoin('p.city', 'c')
            ->leftJoin('p.user', 'u')
            ->orderBy('p.updatedAt', 'DESC')
            ->addOrderBy('p.id', 'DESC');

        return match ($status) {
            'deaktiviert' => $builder->where('p.enabled = false')->andWhere('p.deleted = false'),
            'geloescht' => $builder->where('p.deleted = true'),
            default => $builder->where('p.enabled = false OR p.deleted = true'),
        };
    }

    public function findOneForShow(int|string $id): ?Photo
    {
        return $this->createQueryBuilder('p')
            ->leftJoin('p.city', 'c')
            ->addSelect('c')
            ->leftJoin('c.mainSlug', 'cs')
            ->addSelect('cs')
            ->leftJoin('p.ride', 'r')
            ->addSelect('r')
            ->leftJoin('p.user', 'u')
            ->addSelect('u')
            ->where('p.id = :id')
            ->setParameter('id', (int) $id)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Anzahl der Beitraege je Foto in einer Abfrage, statt fuer jedes Foto
     * die ganze Beitragssammlung zu laden, nur um sie zu zaehlen.
     *
     * Bewusst ohne Filter: Die Galerie zaehlte bisher die ungefilterte
     * Sammlung. Fotos ohne Beitrag fehlen im Ergebnis.
     *
     * @param iterable<Photo> $photos
     *
     * @return array<int, int> Foto-ID => Anzahl
     */
    public function countPostsByPhotos(iterable $photos): array
    {
        $ids = [];

        foreach ($photos as $photo) {
            $ids[] = $photo->getId();
        }

        if ([] === $ids) {
            return [];
        }

        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(po.photo) AS photoId', 'COUNT(po.id) AS postCount')
            ->from(Post::class, 'po')
            ->where('po.photo IN (:ids)')
            ->setParameter('ids', $ids)
            ->groupBy('po.photo')
            ->getQuery()
            ->getArrayResult();

        $counts = [];

        foreach ($rows as $row) {
            $counts[(int) $row['photoId']] = (int) $row['postCount'];
        }

        return $counts;
    }

    public function findForTimelineRidePhotoCollector(
        ?\DateTime $startDateTime = null,
        ?\DateTime $endDateTime = null,
        ?int $limit = null
    ) {
        $builder = $this->createQueryBuilder('p');

        $builder
            ->select('p')
            // Gruppiert wird nach Benutzer und Tour, das Item verlinkt die Tour samt Stadt
            ->leftJoin('p.ride', 'r')
            ->addSelect('r')
            ->leftJoin('r.city', 'c')
            ->addSelect('c')
            ->leftJoin('p.user', 'u')
            ->addSelect('u')
            ->where($builder->expr()->eq('p.enabled', ':enabled'))
            ->setParameter('enabled', true)
            ->andWhere($builder->expr()->eq('p.deleted', ':deleted'))
            ->setParameter('deleted', false)
            // Abgeschaltete Staedte sind verborgen.
            ->andWhere('c.enabled IS NULL OR c.enabled = true');

        // Die Timeline ist fuer alle gleich (und gecacht) und zeigt Vorschaubilder.
        self::excludeRestrictedRides($builder, 'r');

        if ($startDateTime) {
            $builder
                ->andWhere($builder->expr()->gte('p.exifCreationDate', ':startDateTime'))
                ->setParameter('startDateTime', $startDateTime);
        }

        if ($endDateTime) {
            $builder
                ->andWhere($builder->expr()->lte('p.exifCreationDate', ':endDateTime'))
                ->setParameter('endDateTime', $endDateTime);
        }

        if ($limit) {
            $builder->setMaxResults($limit);
        }

        $builder->addOrderBy('p.exifCreationDate', 'DESC');

        $query = $builder->getQuery();

        return $query->getResult();
    }

    public function countByUser(User $user): int
    {
        $builder = $this->createQueryBuilder('p');

        $builder
            ->select('COUNT(p)')
            ->where($builder->expr()->eq('p.user', ':user'))
            ->andWhere($builder->expr()->eq('p.enabled', ':enabled'))
            ->andWhere($builder->expr()->eq('p.deleted', ':deleted'))
            ->setParameter('user', $user)
            ->setParameter('enabled', true)
            ->setParameter('deleted', false);

        $query = $builder->getQuery();

        return (int) $query->getSingleScalarResult();
    }

    public function findPhotosForExport(?int $limit = null, ?int $offset = null): array
    {
        $builder = $this->createQueryBuilder('p');

        $builder
            ->select('p')
            ->orderBy('p.exifCreationDate', 'desc')
            ->where($builder->expr()->isNotNull('p.imageGoogleCloudHash'));

        if ($limit) {
            $builder->setMaxResults($limit);
        }

        if ($offset) {
            $builder->setFirstResult($offset);
        }

        $query = $builder->getQuery();

        return $query->getResult();
    }

    /**
     * Welche der Dateinamen dieses Fotos auch ein anderes Foto traegt, das nicht
     * geloescht ist. Diese Dateien darf niemand wegraeumen.
     *
     * @return list<string>
     */
    public function findFileNamesUsedByOtherPhotos(Photo $photo): array
    {
        $names = array_values(array_filter([$photo->getImageName(), $photo->getBackupName()]));

        if ([] === $names) {
            return [];
        }

        $rows = $this->createQueryBuilder('p')
            ->select('p.imageName', 'p.backupName')
            ->where('p.id != :id')
            ->andWhere('p.deleted = false')
            ->andWhere('p.imageName IN (:names) OR p.backupName IN (:names)')
            ->setParameter('id', $photo->getId())
            ->setParameter('names', $names)
            ->getQuery()
            ->getArrayResult();

        return array_values(array_intersect($names, [...array_column($rows, 'imageName'), ...array_column($rows, 'backupName')]));
    }

    /**
     * Fotos, deren Frist abgelaufen ist und deren Dateien noch liegen (#1713). Der
     * zweite Teil der Bedingung ist eine Sicherung: ein sichtbares Foto nie.
     *
     * @return list<int>
     */
    public function findIdsRemovedBefore(\DateTime $removedBefore): array
    {
        return array_map(intval(...), $this->createQueryBuilder('p')
            ->select('p.id')
            ->where('p.removedAt < :removedBefore')
            ->andWhere('p.purgedAt IS NULL')
            ->andWhere('p.deleted = true')
            ->setParameter('removedBefore', $removedBefore)
            ->orderBy('p.id', 'ASC')
            ->getQuery()
            ->getSingleColumnResult());
    }

    /** Unsichtbare Fotos ohne Zeitpunkt; sie behalten ihre Dateien. */
    public function countHiddenWithoutRemovalTime(): int
    {
        return (int) $this->createQueryBuilder('p')
            ->select('COUNT(p.id)')
            ->where('p.removedAt IS NULL')
            ->andWhere('p.purgedAt IS NULL')
            ->andWhere('p.deleted = true OR p.enabled = false')
            ->getQuery()
            ->getSingleScalarResult();
    }
}
