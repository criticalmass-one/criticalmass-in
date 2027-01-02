<?php declare(strict_types=1);

namespace App\Repository;

use App\Criticalmass\Visibility\ContentPlace;
use App\Criticalmass\Util\DateTimeUtil;
use App\Criticalmass\Util\LikePattern;
use App\Entity\BlockedCity;
use App\Entity\City;
use App\Entity\CityCycle;
use App\Entity\Location;
use App\Entity\Region;
use App\Entity\Ride;
use App\Entity\CitySlug;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\AbstractQuery;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Query\ResultSetMapping;
use Doctrine\Persistence\ManagerRegistry;

class RideRepository extends ServiceEntityRepository
{
    /** a ride still counts as "current" for this many hours after its start time */
    public const CURRENT_RIDE_GRACE_HOURS = 4;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Ride::class);
    }

    /**
     * Die nächsten aktiven Touren einer Stadt, für Terminbild und Widget.
     * Abgesagte (deaktivierte) Touren fehlen bewusst.
     *
     * @return list<Ride>
     */
    public function findUpcomingEnabledRidesForCity(City $city, int $limit): array
    {
        $dateTime = \DateTime::createFromFormat('U', (string) time());

        return $this->createQueryBuilder('r')
            ->where('r.city = :city')
            ->andWhere('r.dateTime >= :dateTime')
            ->andWhere('r.enabled = :enabled')
            ->setParameter('city', $city)
            ->setParameter('dateTime', $dateTime)
            ->setParameter('enabled', true)
            ->addOrderBy('r.dateTime', 'ASC')
            ->addOrderBy('r.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Fruehester Startzeitpunkt, ab dem eine Tour noch als "aktuell" gilt:
     * jetzt minus CURRENT_RIDE_GRACE_HOURS. Gilt fuer findCurrentRideForCity()
     * und findCurrentRidesIndexedByCityId() gleichermassen.
     *
     * Unqualifiziertes time(), damit ClockMock die Uhr in Tests stellen kann.
     */
    private function getCurrentRideThreshold(): \DateTime
    {
        return (new \DateTime('@' . time()))
            ->modify(sprintf('-%d hours', self::CURRENT_RIDE_GRACE_HOURS));
    }

    public function findCurrentRideForCity(City $city, bool $cycleMandatory = false, bool $slugsAllowed = true): ?Ride
    {
        $dateTime = $this->getCurrentRideThreshold();

        $builder = $this->createQueryBuilder('r');

        $builder
            ->select('r')
            ->where($builder->expr()->gte('r.dateTime', ':dateTime'))
            ->andWhere($builder->expr()->eq('r.city', ':city'))
            ->addOrderBy('r.dateTime', 'ASC')
            // Zweites Ordnungsmerkmal, damit bei Gleichstand nicht der Zufall
            // entscheidet: In Hamburg liegen drei Fahrten auf dem 4. Oktober,
            // und je nachdem, welche die Datenbank zuerst liefert, zeigt die
            // Stadtseite eine andere "naechste Tour" — mit einer anderen
            // Adresse, weil zwei davon einen Slug tragen. Das hat einen Test
            // unzuverlaessig gemacht (rot, gruen, rot bei identischem Stand),
            // aber es betrifft genauso die Seite selbst.
            ->addOrderBy('r.id', 'ASC')
            // Abgesagte oder stillgelegte Touren nicht als naechsten Termin anbieten.
            ->andWhere($builder->expr()->eq('r.enabled', ':enabled'))
            ->setParameter('dateTime', $dateTime)
            ->setParameter('city', $city)
            ->setParameter('enabled', true);

        if ($cycleMandatory === true) {
            $builder->andWhere($builder->expr()->isNotNull('r.cycle'));
        }

        if ($slugsAllowed === false) {
            $builder->andWhere($builder->expr()->isNull('r.slug'));
        }

        $query = $builder->getQuery();
        $query->setMaxResults(1);

        $result = $query->getOneOrNullResult();

        return $result;
    }

    /**
     * Validator und Dublettensuche brauchen auch deaktivierte Touren, sonst legt der
     * Generator sie neu an. Fuer die Anzeige deshalb $onlyEnabled setzen.
     */
    public function findRidesForCity(City $city, string $order = 'DESC', ?int $maxResults = null, bool $onlyEnabled = false): array
    {
        $builder = $this->createQueryBuilder('ride');

        $builder
            ->select('ride')
            ->where($builder->expr()->eq('ride.city', $city->getId()))
            ->addOrderBy('ride.dateTime', $order);

        if ($onlyEnabled) {
            $builder
                ->andWhere($builder->expr()->eq('ride.enabled', ':enabled'))
                ->setParameter('enabled', true);
        }

        if ($maxResults) {
            // Ein Ausschnitt zeigt die juengsten Touren; NULL sortiert PostgreSQL bei DESC nach vorn.
            $builder
                ->andWhere('ride.dateTime IS NOT NULL')
                ->setMaxResults($maxResults);
        }

        $query = $builder->getQuery();

        $result = $query->getResult();

        return $result;
    }

    /**
     * Enabled rides of a city for the subscribable iCal feed: everything from
     * $since on, oldest first. Disabled (cancelled) rides are left out, so they
     * disappear from subscribed calendars.
     *
     * @return Ride[]
     */
    public function findRidesForCityIcalFeed(City $city, \DateTimeInterface $since): array
    {
        $builder = $this->createQueryBuilder('ride');

        $builder
            ->select('ride')
            ->where($builder->expr()->eq('ride.city', ':city'))
            ->andWhere($builder->expr()->eq('ride.enabled', ':enabled'))
            ->andWhere($builder->expr()->gte('ride.dateTime', ':since'))
            ->setParameter('city', $city)
            ->setParameter('enabled', true)
            ->setParameter('since', $since)
            ->addOrderBy('ride.dateTime', 'ASC');

        return $builder->getQuery()->getResult();
    }

    public function findRecentRides(
        $year = null,
        $month = null,
        $maxResults = null,
        $minParticipants = 0,
        $postShuffle = false
    ): array {
        $builder = $this->createQueryBuilder('ride');

        $builder->select('ride');

        if ($minParticipants) {
            $builder->where($builder->expr()->gte('ride.estimatedParticipants', $minParticipants));
        }

        $builder->andWhere(ContentPlace::openCondition(Ride::class, 'ride'));

        if ($month && $year) {
            $builder->andWhere($builder->expr()->eq('MONTH(ride.dateTime)', $month));
            $builder->andWhere($builder->expr()->eq('YEAR(ride.dateTime)', $year));
        }

        $builder->addOrderBy('ride.dateTime', 'DESC');

        $query = $builder->getQuery();

        if ($maxResults) {
            $query->setMaxResults($maxResults);
        }

        $result = $query->getResult();

        if ($postShuffle) {
            $result = array_rand($result);
        }

        return $result;
    }

    public function findCurrentRides($order = 'ASC'): array
    {
        $startDateTime = new \DateTime();
        $startDateTimeInterval = new \DateInterval('P4W'); // four weeks ago
        $startDateTime->add($startDateTimeInterval);

        $endDateTime = new \DateTime();
        $endDateTimeInterval = new \DateInterval('P1W'); // one week after
        $endDateTime->sub($endDateTimeInterval);

        $builder = $this->createQueryBuilder('r');

        $builder
            ->select('r')
            ->join('r.city', 'c')
            ->where($builder->expr()->lte('r.dateTime', ':startDateTime'))
            ->andWhere($builder->expr()->gte('r.dateTime', ':endDateTime'))
            // Abgeschaltete Staedte sind verborgen.
            ->andWhere('c.enabled IS NULL OR c.enabled = true')
            ->orderBy('r.dateTime', $order)
            ->setParameter('startDateTime', $startDateTime)
            ->setParameter('endDateTime', $endDateTime);

        $query = $builder->getQuery();

        return $query->getResult();
    }

    public function findByCityAndMonth(City $city, \DateTime $monthDateTime): array
    {
        $startDateTime = DateTimeUtil::getMonthStartDateTime($monthDateTime);
        $endDateTime = DateTimeUtil::getMonthEndDateTime($monthDateTime);

        $builder = $this->createQueryBuilder('r');

        $builder->select('r')
            ->where($builder->expr()->gte('r.dateTime', ':startDateTime'))
            ->andWhere($builder->expr()->lte('r.dateTime', ':endDateTime'))
            ->andWhere($builder->expr()->eq('r.city', ':city'))
            ->addOrderBy('r.dateTime', 'ASC')
            ->setParameter('startDateTime', $startDateTime)
            ->setParameter('endDateTime', $endDateTime)
            ->setParameter('city', $city);

        $query = $builder->getQuery();

        return $query->getResult();
    }

    public function findByDate(\DateTime $date): array
    {
        $startDateTime = DateTimeUtil::getDayStartDateTime($date);
        $endDateTime = DateTimeUtil::getDayEndDateTime($date);

        $builder = $this->createQueryBuilder('r');

        $builder->select('r')
            ->where($builder->expr()->gte('r.dateTime', ':startDateTime'))
            ->andWhere($builder->expr()->lte('r.dateTime', ':endDateTime'))
            ->andWhere(ContentPlace::openCondition(Ride::class, 'r'))
            ->addOrderBy('r.dateTime', 'ASC')
            ->setParameter('startDateTime', $startDateTime)
            ->setParameter('endDateTime', $endDateTime);

        $query = $builder->getQuery();

        return $query->getResult();
    }

    public function findOneByCityAndSlug(City $city, string $slug): ?Ride
    {
        $builder = $this->createQueryBuilder('r');

        $builder->select('r')
            ->where($builder->expr()->eq('r.city', ':city'))
            ->andWhere($builder->expr()->eq('r.slug', ':slug'))
            ->setParameter('city', $city)
            ->setParameter('slug', $slug)
            // Teilen sich zwei Touren einen Slug, gehoert die Adresse der aelteren.
            ->orderBy('r.id', 'ASC')
            ->setMaxResults(1);

        $query = $builder->getQuery();

        return $query->getOneOrNullResult();
    }

    /**
     * Ob eine andere Tour der Stadt den Slug schon hat, auch eine abgesagte.
     */
    public function isSlugTaken(City $city, string $slug, ?int $exceptRideId = null): bool
    {
        $builder = $this->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->where('r.city = :city')
            ->andWhere('r.slug = :slug')
            ->setParameter('city', $city)
            ->setParameter('slug', $slug);

        if (null !== $exceptRideId) {
            $builder
                ->andWhere('r.id != :id')
                ->setParameter('id', $exceptRideId);
        }

        return (int) $builder->getQuery()->getSingleScalarResult() > 0;
    }

    public function findOneByCitySlugAndSlug(string $citySlug, string $rideSlug): ?Ride
    {
        $builder = $this->createQueryBuilder('r');

        // Stadt und Hauptslug gleich mitladen, damit getCity() und object_path() keine Abfrage mehr ausloesen
        $builder
            ->select('r', 'c', 'ms')
            ->join('r.city', 'c')
            ->join('c.slugs', 'cs')
            ->leftJoin('c.mainSlug', 'ms')
            ->where($builder->expr()->eq('cs.slug', ':citySlug'))
            ->andWhere($builder->expr()->eq('r.slug', ':rideSlug'))
            ->setParameter('citySlug', $citySlug)
            ->setParameter('rideSlug', $rideSlug)
            ->orderBy('r.id', 'ASC')
            ->setMaxResults(1);

        $query = $builder->getQuery();

        return $query->getOneOrNullResult();
    }

    /**
     * Stehen an einem Tag mehrere Touren, gehoert die Adresse mit dem Datum der Tour ohne
     * eigenen Slug; die anderen haben ihre eigene Adresse. Danach entscheidet die Nummer,
     * damit immer dieselbe Tour erscheint.
     */
    private function preferRideOfTheDateUrl(QueryBuilder $builder): void
    {
        $builder
            ->addSelect("CASE WHEN r.slug IS NULL OR r.slug = '' THEN 0 ELSE 1 END AS HIDDEN hasOwnSlug")
            ->addOrderBy('hasOwnSlug', 'ASC')
            ->addOrderBy('r.id', 'ASC');
    }

    /**
     * Wie findCityRideByDate(), loest die Stadt aber direkt ueber den Slug auf (eine Abfrage statt zwei).
     */
    public function findOneByCitySlugAndDay(string $citySlug, \DateTime $dateTime): ?Ride
    {
        $builder = $this->createQueryBuilder('r');

        $builder
            ->select('r', 'c', 'ms')
            ->join('r.city', 'c')
            ->join('c.slugs', 'cs')
            ->leftJoin('c.mainSlug', 'ms')
            ->where($builder->expr()->eq('cs.slug', ':citySlug'))
            ->andWhere($builder->expr()->gte('r.dateTime', ':fromDateTime'))
            ->andWhere($builder->expr()->lte('r.dateTime', ':untilDateTime'))
            ->setParameter('citySlug', $citySlug)
            ->setParameter('fromDateTime', DateTimeUtil::getDayStartDateTime($dateTime))
            ->setParameter('untilDateTime', DateTimeUtil::getDayEndDateTime($dateTime))
            ->setMaxResults(1);

        $this->preferRideOfTheDateUrl($builder);

        return $builder->getQuery()->getOneOrNullResult();
    }

    /**
     * Erste Tour des Monats wie array_shift(findByCityAndMonth()), Stadt direkt ueber den Slug.
     */
    public function findFirstByCitySlugAndMonth(string $citySlug, \DateTime $monthDateTime): ?Ride
    {
        $builder = $this->createQueryBuilder('r');

        $builder
            ->select('r', 'c', 'ms')
            ->join('r.city', 'c')
            ->join('c.slugs', 'cs')
            ->leftJoin('c.mainSlug', 'ms')
            ->where($builder->expr()->eq('cs.slug', ':citySlug'))
            ->andWhere($builder->expr()->gte('r.dateTime', ':startDateTime'))
            ->andWhere($builder->expr()->lte('r.dateTime', ':endDateTime'))
            ->addOrderBy('r.dateTime', 'ASC')
            ->setParameter('citySlug', $citySlug)
            ->setParameter('startDateTime', DateTimeUtil::getMonthStartDateTime($monthDateTime))
            ->setParameter('endDateTime', DateTimeUtil::getMonthEndDateTime($monthDateTime))
            ->setMaxResults(1);

        $this->preferRideOfTheDateUrl($builder);

        return $builder->getQuery()->getOneOrNullResult();
    }

    public function findFrontpageRides(): array
    {
        $startDateTime = new \DateTime();
        $startDateTimeInterval = new \DateInterval('P8W');
        $startDateTime->add($startDateTimeInterval);

        $endDateTime = new \DateTime();
        $endDateTimeInterval = new \DateInterval('P1D');
        $endDateTime->sub($endDateTimeInterval);

        $builder = $this->createQueryBuilder('r');

        $builder->select('r, city')
            ->join('r.city', 'city')
            ->where($builder->expr()->lte('r.dateTime', ':startDateTime'))
            ->andWhere($builder->expr()->gte('r.dateTime', ':endDateTime'))
            ->andWhere($builder->expr()->eq('city.enabled', ':enabled'))
            ->addOrderBy('r.dateTime', 'ASC')
            ->addOrderBy('r.city', 'ASC')
            ->setParameter('startDateTime', $startDateTime)
            ->setParameter('endDateTime', $endDateTime)
            ->setParameter('enabled', true);

        CityRepository::addActiveCityCondition($builder, 'city');

        $query = $builder->getQuery();

        return $query->getResult();
    }

    public function findEstimatedRides(?int $year = null, ?int $month = null): array
    {
        $builder = $this->createQueryBuilder('ride');

        $builder
            ->select('ride')
            ->addSelect('city')
            ->join('ride.estimates', 'estimates')
            ->join('ride.city', 'city')
            ->andWhere(ContentPlace::openCondition(Ride::class, 'ride'))
            ->andWhere('ride.dateTime IS NOT NULL')
            ->orderBy('ride.dateTime', 'ASC')
            ->addOrderBy('city.city', 'ASC');

        if ($year && $month) {
            $builder
                ->andWhere($builder->expr()->eq('MONTH(ride.dateTime)', $month))
                ->andWhere($builder->expr()->eq('YEAR(ride.dateTime)', $year));
        }

        $query = $builder->getQuery();

        return $query->getResult();
    }

    public function findRidesInInterval(?\DateTime $startDateTime = null, ?\DateTime $endDateTime = null)
    {
        if (!$startDateTime) {
            $startDateTime = new \DateTime();
        }

        if (!$endDateTime) {
            $endDate = new \DateTime();
            $dayInterval = new \DateInterval('P1M');
            $endDateTime = $endDate->add($dayInterval);
        }

        $builder = $this->createQueryBuilder('ride');

        $builder
            ->select('ride')
            // Stadt (+ Haupt-Slug für object_path) eager laden: die Kalenderliste
            // rendert je Zeile ride.city.city und object_path(ride.city) → sonst N+1.
            ->addSelect('city', 'mainSlug')
            ->leftJoin('ride.city', 'city')
            ->leftJoin('city.mainSlug', 'mainSlug')
            ->where($builder->expr()->gt('ride.dateTime', ':startDateTime'))
            ->andWhere($builder->expr()->lt('ride.dateTime', ':endDateTime'))
            ->andWhere(ContentPlace::openCondition(Ride::class, 'ride'))
            ->addOrderBy('ride.dateTime', 'ASC')
            ->setParameter('startDateTime', $startDateTime)
            ->setParameter('endDateTime', $endDateTime);

        $query = $builder->getQuery();

        return $query->getResult();
    }

    /**
     * Touren fuer die Übersichtskarte: alles in einem Zeitfenster, samt Stadt und
     * Haupt-Slug in einer Abfrage.
     *
     * Deaktivierte Touren kommen bewusst mit — die Karte zeigt sie als
     * abgesagt, wie der Kalender. Deaktivierte Staedte dagegen nicht.
     *
     * @return list<Ride>
     */
    public function findForMapBetween(\DateTimeInterface $from, \DateTimeInterface $until): array
    {
        $builder = $this->createQueryBuilder('ride');

        $builder
            ->select('ride', 'city', 'mainSlug')
            ->join('ride.city', 'city')
            ->leftJoin('city.mainSlug', 'mainSlug')
            ->where($builder->expr()->eq('city.enabled', ':enabled'))
            ->andWhere($builder->expr()->gte('ride.dateTime', ':from'))
            ->andWhere($builder->expr()->lt('ride.dateTime', ':until'))
            ->addOrderBy('ride.dateTime', 'ASC')
            ->setParameter('enabled', true)
            ->setParameter('from', $from)
            ->setParameter('until', $until);

        return $builder->getQuery()->getResult();
    }

    public function findRidesByDateTimeMonth(\DateTime $dateTime): array
    {
        $startDateTime = DateTimeUtil::getMonthStartDateTime($dateTime);
        $endDateTime = DateTimeUtil::getMonthEndDateTime($dateTime);

        return $this->findRidesInInterval($startDateTime, $endDateTime);
    }

    public function findCityRideByDate(City $city, \DateTime $dateTime): ?Ride
    {
        $fromDateTime = DateTimeUtil::getDayStartDateTime($dateTime);
        $untilDateTime = DateTimeUtil::getDayEndDateTime($dateTime);

        $builder = $this->createQueryBuilder('r');

        $builder
            ->select('r')
            ->where($builder->expr()->eq('r.city', ':city'))
            ->andWhere($builder->expr()->gte('r.dateTime', ':fromDateTime'))
            ->andWhere($builder->expr()->lte('r.dateTime', ':untilDateTime'))
            ->setParameter('city', $city)
            ->setParameter('fromDateTime', $fromDateTime)
            ->setParameter('untilDateTime', $untilDateTime)
            ->setMaxResults(1);

        $this->preferRideOfTheDateUrl($builder);

        $query = $builder->getQuery();

        return $query->getOneOrNullResult();
    }

    public function findByCitySlugAndRideDate(string $citySlug, string $rideDate): ?Ride
    {
        $rideDateTime = new \DateTime($rideDate);
        $fromDateTime = DateTimeUtil::getDayStartDateTime($rideDateTime);
        $untilDateTime = DateTimeUtil::getDayEndDateTime($rideDateTime);

        $builder = $this->createQueryBuilder('r');

        $builder
            ->select('r')
            ->join('r.city', 'c')
            ->join('c.slugs', 'cs')
            ->where($builder->expr()->eq('cs.slug', ':citySlug'))
            ->andWhere($builder->expr()->gte('r.dateTime', ':fromDateTime'))
            ->andWhere($builder->expr()->lte('r.dateTime', ':untilDateTime'))
            ->setParameter('citySlug', $citySlug)
            ->setParameter('fromDateTime', $fromDateTime)
            ->setParameter('untilDateTime', $untilDateTime)
            ->setMaxResults(1);

        $this->preferRideOfTheDateUrl($builder);

        $query = $builder->getQuery();

        return $query->getOneOrNullResult();
    }

    public function getPreviousRideWithSubrides(Ride $ride): ?Ride
    {
        $builder = $this->createQueryBuilder('r');

        $builder
            ->select('r')
            ->join('r.subrides', 'sr')
            ->where($builder->expr()->lt('r.dateTime', ':dateTime'))
            ->andWhere($builder->expr()->eq('r.city', ':city'))
            ->addOrderBy('r.dateTime', 'DESC')
            ->setMaxResults(1)
            ->setParameter('city', $ride->getCity())
            ->setParameter('dateTime', $ride->getDateTime());

        $query = $builder->getQuery();

        return $query->getOneOrNullResult();
    }

    /**
     * Vorheriger Ride DERSELBEN Stadt (#1353): das generische
     * ordered-entities-Bundle scopt die City nicht zuverlässig und navigiert
     * stadtübergreifend, daher hier eine explizit stadt-gescopte Abfrage.
     */
    public function getPreviousRide(Ride $ride): ?Ride
    {
        $builder = $this->createQueryBuilder('r');

        $builder
            ->select('r')
            ->where($builder->expr()->lt('r.dateTime', ':dateTime'))
            ->andWhere($builder->expr()->eq('r.city', ':city'))
            ->addOrderBy('r.dateTime', 'DESC')
            ->setMaxResults(1)
            ->setParameter('city', $ride->getCity())
            ->setParameter('dateTime', $ride->getDateTime());

        return $builder->getQuery()->getOneOrNullResult();
    }

    /**
     * Nächster Ride DERSELBEN Stadt (#1353).
     */
    public function getNextRide(Ride $ride): ?Ride
    {
        $builder = $this->createQueryBuilder('r');

        $builder
            ->select('r')
            ->where($builder->expr()->gt('r.dateTime', ':dateTime'))
            ->andWhere($builder->expr()->eq('r.city', ':city'))
            ->addOrderBy('r.dateTime', 'ASC')
            ->setMaxResults(1)
            ->setParameter('city', $ride->getCity())
            ->setParameter('dateTime', $ride->getDateTime());

        return $builder->getQuery()->getOneOrNullResult();
    }

    public function getLocationsForCity(City $city): array
    {
        $builder = $this->createQueryBuilder('r');

        // Ein Ortsname kommt ueber die Jahre mit leicht abweichenden Koordinaten
        // vor — auf der Produktion bis zu 18 Paare fuer denselben Ort. MySQL
        // greift sich davon stillschweigend eines heraus, PostgreSQL lehnt die
        // Abfrage ab, weil die Koordinaten weder gruppiert noch aggregiert sind.
        // Der Mittelwert liefert statt einer beliebigen Zeile den Schwerpunkt
        // aller erfassten Punkte und bleibt bei einer Zeile je Ortsname.
        $builder
            ->select([
                'r.location',
                'AVG(r.latitude) AS latitude',
                'AVG(r.longitude) AS longitude'
            ])
            ->where($builder->expr()->eq('r.city', ':city'))
            ->andWhere($builder->expr()->isNotNull('r.location'))
            ->orderBy('r.location', 'ASC')
            ->groupBy('r.location')
            ->setParameter('city', $city);

        $query = $builder->getQuery();

        $result = $query->getResult();

        return $result;
    }

    /**
     * Naechste Tour je Stadt fuer alle Staedte in einer Abfrage, nach denselben
     * Regeln wie findCurrentRideForCity() (frueheste zuerst, bei Gleichstand die
     * kleinere ID). Fuer die Staedteliste, die sonst je Stadt einzeln fragt.
     *
     * @return array<int, Ride> nach City-ID
     */
    public function findCurrentRidesIndexedByCityId(): array
    {
        $dateTime = $this->getCurrentRideThreshold();

        $builder = $this->createQueryBuilder('r');

        $builder
            ->select('r')
            ->where($builder->expr()->gte('r.dateTime', ':dateTime'))
            // Wie findCurrentRideForCity(): abgesagte Touren nicht als naechsten Termin zeigen.
            ->andWhere($builder->expr()->eq('r.enabled', ':enabled'))
            ->addOrderBy('r.dateTime', 'ASC')
            ->addOrderBy('r.id', 'ASC')
            ->setParameter('dateTime', $dateTime)
            ->setParameter('enabled', true);

        $result = [];

        foreach ($builder->getQuery()->getResult() as $ride) {
            $cityId = $ride->getCity()?->getId();

            if (null !== $cityId && !isset($result[$cityId])) {
                $result[$cityId] = $ride;
            }
        }

        return $result;
    }

    /**
     * @return array<int, int> Anzahl der Touren nach City-ID
     */
    public function countRidesIndexedByCityId(): array
    {
        $builder = $this->createQueryBuilder('r');

        $builder
            ->select('IDENTITY(r.city) AS cityId', 'COUNT(r.id) AS rideCount')
            ->where($builder->expr()->isNotNull('r.city'))
            ->groupBy('r.city');

        $result = [];

        foreach ($builder->getQuery()->getArrayResult() as $row) {
            $result[(int) $row['cityId']] = (int) $row['rideCount'];
        }

        return $result;
    }

    public function countRidesByCity(City $city): int
    {
        $builder = $this->createQueryBuilder('r');

        $builder
            ->select('COUNT(r)')
            ->where($builder->expr()->eq('r.city', ':city'))
            ->setParameter('city', $city);

        $query = $builder->getQuery();

        return (int) $query->getSingleScalarResult();
    }

    public function findRidesWithFacebook(): array
    {
        $builder = $this->createQueryBuilder('r');

        $builder
            ->select('r')
            ->where($builder->expr()->isNotNull('r.facebook'))
            ->orderBy('r.dateTime', 'DESC');

        $query = $builder->getQuery();

        return $query->getResult();
    }

    public function findRidesWithFacebookInInterval(
        ?\DateTime $startDateTime = null,
        ?\DateTime $endDateTime = null
    ): array {
        if (!$startDateTime) {
            $startDateTime = new \DateTime();
        }

        if (!$endDateTime) {
            $endDate = new \DateTime();
            $dayInterval = new \DateInterval('P1M');
            $endDateTime = $endDate->add($dayInterval);
        }

        $builder = $this->createQueryBuilder('r');

        $builder
            ->select('r')
            ->where($builder->expr()->gt('r.dateTime', ':startDateTime'))
            ->andWhere($builder->expr()->lt('r.dateTime', ':endDateTime'))
            ->andWhere($builder->expr()->isNotNull('r.facebook'))
            ->orderBy('r.dateTime', 'DESC')
            ->setParameter('startDateTime', $startDateTime)
            ->setParameter('endDateTime', $endDateTime);

        $query = $builder->getQuery();

        return $query->getResult();
    }

    public function findRidesWithoutStatisticsForCity(City $city, bool $pastOnly = true): array
    {
        $builder = $this->createQueryBuilder('ride');

        $builder->select('ride');
        $builder->where($builder->expr()->orX(
            $builder->expr()->isNull('ride.estimatedParticipants'),
            $builder->expr()->isNull('ride.estimatedDuration'),
            $builder->expr()->isNull('ride.estimatedDistance')
        ));

        $builder->andWhere($builder->expr()->eq('ride.city', $city->getId()));

        if ($pastOnly) {
            $dateTime = new \DateTime();

            $builder->andWhere($builder->expr()->lt('ride.dateTime', ':pastDateTime'))
                ->setParameter('pastDateTime', $dateTime);
        }
        $builder->orderBy('ride.dateTime', 'DESC');

        $query = $builder->getQuery();

        return $query->getResult();
    }

    public function findRides(
        ?\DateTimeInterface $fromDateTime = null,
        ?\DateTimeInterface $untilDateTime = null,
        ?City $city = null,
        ?Region $region = null
    ): array {
        $builder = $this->createQueryBuilder('ride');

        // Die Stadt gleich mitladen: Kalender und Karte brauchen sie fuer jede
        // Tour, sonst laedt Doctrine jede Stadt einzeln nach.
        $builder
            ->select('ride', 'city')
            ->join('ride.city', 'city')
            ->where($builder->expr()->eq('city.enabled', ':enabled'))
            ->setParameter('enabled', true);

        if ($city) {
            $builder
                ->andWhere($builder->expr()->eq('city', ':city'))
                ->setParameter('city', $city);
        }

        if ($region) {
            $builder
                ->leftJoin('city.region', 'region1')
                ->leftJoin('region1.parent', 'region2')
                ->leftJoin('region2.parent', 'region3')
                ->andWhere(
                    $builder->expr()->orX(
                        $builder->expr()->eq('region1', ':region'),
                        $builder->expr()->eq('region2', ':region'),
                        $builder->expr()->eq('region3', ':region')
                    )
                )
                ->setParameter('region', $region);
        }

        if ($fromDateTime) {
            $builder
                ->andWhere($builder->expr()->gt('ride.dateTime', ':fromDateTime'))
                ->setParameter('fromDateTime', $fromDateTime);
        }

        if ($untilDateTime) {
            $builder
                ->andWhere($builder->expr()->lt('ride.dateTime', ':untilDateTime'))
                ->setParameter('untilDateTime', $untilDateTime);
        }

        $builder
            ->addOrderBy('city.city', 'ASC')
            ->addOrderBy('ride.dateTime', 'DESC');

        $query = $builder->getQuery();

        return $query->getResult();
    }

    /**
     * Laedt fuer /api/ride?extended=true Stadt (samt slugs), Zyklus und Beitraege
     * aller Touren gesammelt, statt sie beim Serialisieren je Tour einzeln zu holen.
     *
     * tracks, subrides, photos und socialNetworkProfiles bleiben bewusst lazy: ohne
     * #[OrderBy] liefert PostgreSQL sie in physischer Reihenfolge (ctid), die bei
     * einem Teil der Touren nicht der id-Reihenfolge entspricht. Ein Vorabladen
     * wuerde die Reihenfolge im JSON veraendern. Nur die langen Listen, die es
     * allein mit Token gibt, laden auch sie vorab ($withCollections): Dort waeren
     * es sonst vier weitere Abfragen je Tour.
     *
     * @param array<Ride> $rides
     */
    public function prefetchExtendedListAssociations(array $rides, bool $withCollections = false): void
    {
        if ([] === $rides) {
            return;
        }

        // Ergebnisse werden verworfen: der Hydrator initialisiert Proxys und
        // Collections der bereits verwalteten Touren.
        $this->createQueryBuilder('r')
            ->select('r', 'c', 'cs', 'cy')
            ->leftJoin('r.city', 'c')
            ->leftJoin('c.slugs', 'cs')
            ->leftJoin('r.cycle', 'cy')
            ->where('r IN (:rides)')
            ->setParameter('rides', $rides)
            ->orderBy('cs.id', 'ASC')
            ->getQuery()
            ->getResult();

        $collections = $withCollections ? ['posts', 'tracks', 'photos', 'subrides', 'socialNetworkProfiles'] : ['posts'];

        foreach ($collections as $collection) {
            $builder = $this->createQueryBuilder('r')
                ->select('r', 'p')
                ->leftJoin('r.' . $collection, 'p')
                ->where('r IN (:rides)')
                ->setParameter('rides', $rides)
                ->orderBy('p.id', 'ASC');

            if ('tracks' === $collection) {
                // Inverse Seite eines OneToOne, wuerde sonst je Track einzeln geladen.
                $builder->leftJoin('p.rideEstimate', 're')->addSelect('re');
            }

            $builder->getQuery()->getResult();
        }
    }

    public function findRidesInRegionInInterval(
        Region $region,
        ?\DateTime $startDateTime = null,
        ?\DateTime $endDateTime = null
    ): array {
        $builder = $this->createQueryBuilder('ride');

        $builder->select(['ride', 'city', 'region1']);

        $builder->join('ride.city', 'city');
        $builder->join('city.region', 'region1');

        $builder->where($builder->expr()->eq('region1.parent', $region->getId()))
            ->andWhere(ContentPlace::openCondition(Ride::class, 'ride'));

        if ($startDateTime) {
            $builder->andWhere($builder->expr()->gt('ride.dateTime', ':startDateTime'))
                ->setParameter('startDateTime', $startDateTime);
        }

        if ($endDateTime) {
            $builder->andWhere($builder->expr()->lt('ride.dateTime', ':endDateTime'))
                ->setParameter('endDateTime', $endDateTime);
        }

        $builder->addOrderBy('city.city', 'ASC');
        $builder->addOrderBy('ride.dateTime', 'DESC');

        $query = $builder->getQuery();

        return $query->getResult();
    }

    public function findForTimelineRideEditCollector(
        ?\DateTime $startDateTime = null,
        ?\DateTime $endDateTime = null,
        ?int $limit = null
    ): array {
        $builder = $this->createQueryBuilder('r');

        $builder
            ->select('r')
            // Stadt fuer object_path(ride), Benutzer fuer Name und Profilbild im Item
            ->leftJoin('r.city', 'c')
            ->addSelect('c')
            ->leftJoin('r.user', 'u')
            ->addSelect('u')
            ->where($builder->expr()->isNotNull('r.updatedAt'))
            // Abgeschaltete Staedte sind verborgen.
            ->andWhere('c.enabled IS NULL OR c.enabled = true');

        if ($startDateTime) {
            $builder
                ->andWhere($builder->expr()->gte('r.updatedAt', ':startDateTime'))
                ->setParameter('startDateTime', $startDateTime);
        }

        if ($endDateTime) {
            $builder
                ->andWhere($builder->expr()->lte('r.updatedAt', ':endDateTime'))
                ->setParameter('endDateTime', $endDateTime);
        }

        if ($limit) {
            $builder
                ->setMaxResults($limit);
        }

        $builder
            ->addOrderBy('r.updatedAt', 'DESC');

        $query = $builder->getQuery();

        return $query->getResult();
    }

    public function findRidesByCycleInInterval(
        CityCycle $cityCycle,
        \DateTime $startDateTime,
        \DateTime $endDateTime
    ): array {
        $builder = $this->createQueryBuilder('r');

        $builder
            ->select('r')
            ->where($builder->expr()->gt('r.dateTime', ':startDateTime'))
            ->andWhere($builder->expr()->lt('r.dateTime', ':endDateTime'))
            ->andWhere($builder->expr()->eq('r.cycle', ':cityCycle'))
            ->addOrderBy('r.dateTime', 'ASC')
            ->setParameter('startDateTime', $startDateTime)
            ->setParameter('endDateTime', $endDateTime)
            ->setParameter('cityCycle', $cityCycle);

        $query = $builder->getQuery();

        return $query->getResult();
    }

    public function findMostPopularRides(int $limit = 10): array
    {
        $qb = $this->createQueryBuilder('r');

        $qb
            ->addOrderBy('r.estimatedParticipants', 'DESC')
            ->where($qb->expr()->isNotNull('r.estimatedParticipants'))
            ->andWhere('r.dateTime IS NOT NULL')
            ->andWhere(ContentPlace::openCondition(Ride::class, 'r'))
            ->setMaxResults($limit);

        $query = $qb->getQuery();

        return $query->getResult();
    }

    public function findLongestDistanceRides(int $limit = 10): array
    {
        $qb = $this->createQueryBuilder('r');

        $qb
            ->addOrderBy('r.estimatedDistance', 'DESC')
            ->where($qb->expr()->isNotNull('r.estimatedDistance'))
            ->andWhere('r.dateTime IS NOT NULL')
            ->andWhere(ContentPlace::openCondition(Ride::class, 'r'))
            ->setMaxResults($limit);

        $query = $qb->getQuery();

        return $query->getResult();
    }

    public function findLongestDurationRides(int $limit = 10): array
    {
        $qb = $this->createQueryBuilder('r');

        $qb
            ->addOrderBy('r.estimatedDuration', 'DESC')
            ->where($qb->expr()->isNotNull('r.estimatedDuration'))
            ->andWhere('r.dateTime IS NOT NULL')
            ->andWhere(ContentPlace::openCondition(Ride::class, 'r'))
            ->setMaxResults($limit);

        $query = $qb->getQuery();

        return $query->getResult();
    }

    public function findByCycle(CityCycle $cityCycle, string $orderDireciton = 'DESC'): array
    {
        $builder = $this->createQueryBuilder('r');

        $builder
            ->select('r')
            ->where($builder->expr()->eq('r.cycle', ':cycle'))
            ->andWhere('r.dateTime IS NOT NULL')
            ->addOrderBy('r.dateTime', $orderDireciton)
            ->setParameter('cycle', $cityCycle);


        $query = $builder->getQuery();

        return $query->getResult();
    }

    public function findRidesForLocation(Location $location, float $radiusInMeters = 500, int $limit = 25): array
    {
        if (!$location->getLatitude() || !$location->getLongitude()) {
            return [];
        }

        $latitude = $location->getLatitude();
        $longitude = $location->getLongitude();
        // Die Umkreissuche liefert nur IDs; die Touren laedt danach DQL vollstaendig.
        // Eine per ResultSetMapping halb gefuellte Stadt bliebe sonst in der Identity
        // Map haengen und ersetzte auch location.city (#1574).
        $rsm = new ResultSetMapping();
        $rsm->addScalarResult('id', 'id', 'integer');

        // Der Spaltenname bleibt unquotiert. Doctrine legt die Spalte selbst
        // unquotiert an, PostgreSQL faltet sie also auf "datetime" — und
        // dieselbe Faltung trifft die Abfrage. Ein "dateTime" in
        // Anfuehrungszeichen wuerde dort dagegen ins Leere greifen.
        //
        // Die Entfernung steht in einer Unterabfrage, damit sich danach im WHERE
        // darauf filtern laesst. Vorher stand hier ein HAVING ohne GROUP BY, das
        // sich auf einen Alias der Auswahl bezog: MySQL laesst beides durchgehen,
        // PostgreSQL keines von beidem.
        // ST_DWithin statt Haversine: Die Bedingung nutzt den GiST-Index auf
        // (coordinates::geography) aus Version20261229210000. Damit entfaellt auch
        // die Unterabfrage, die nur noetig war, um auf die selbst gerechnete Entfernung filtern zu koennen —
        // ein HAVING ohne GROUP BY laesst PostgreSQL nicht durchgehen.
        //
        // Der Radius kommt bereits in Metern herein, und ueber geography rechnet
        // ST_DWithin ebenfalls in Metern.
        $sql = <<<SQL
SELECT r.id
FROM ride r
INNER JOIN city c ON r.city_id = c.id
INNER JOIN cityslug cs ON cs.id = c.main_slug_id
WHERE r.coordinates IS NOT NULL
  AND ST_DWithin(
        r.coordinates::geography,
        ST_SetSRID(ST_MakePoint(:longitude, :latitude), 4326)::geography,
        :radius
      )
  AND (c.enabled IS NULL OR c.enabled = true OR c.id = :city)
ORDER BY r.dateTime DESC
LIMIT :limit
SQL;

        $query = $this->getEntityManager()->createNativeQuery($sql, $rsm);
        $query->setParameter('latitude', $latitude);
        $query->setParameter('longitude', $longitude);
        $query->setParameter('radius', $radiusInMeters);
        // Die Stadt des Ortes selbst: Wer ihn aufrufen darf, sieht auch ihre Touren.
        $query->setParameter('city', $location->getCity()?->getId(), \Doctrine\DBAL\ParameterType::INTEGER);
        $query->setParameter('limit', $limit, \Doctrine\DBAL\ParameterType::INTEGER);

        $ids = array_column($query->getScalarResult(), 'id');

        if ([] === $ids) {
            return [];
        }

        return $this->createQueryBuilder('r')
            ->select('r', 'c', 'cs')
            ->join('r.city', 'c')
            ->join('c.mainSlug', 'cs')
            ->where('r.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->orderBy('r.dateTime', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function searchByQuery(string $query, int $maxResults = 50): array
    {
        $qb = $this->createQueryBuilder('r');
        $expr = $qb->expr();

        $qb
            ->join('r.city', 'c')
            ->where($expr->eq('r.enabled', ':enabled'))
            ->andWhere($expr->eq('c.enabled', ':enabled'))
            ->setParameter('enabled', true);

        if ($query !== '') {
            // LOWER() auf beiden Seiten, weil PostgreSQL LIKE im Gegensatz zu MySQL
            // schreibungsempfindlich vergleicht.
            $qb->andWhere(
                $expr->orX(
                    $expr->like('LOWER(r.title)', ':q'),
                    $expr->like('LOWER(r.description)', ':q'),
                    $expr->like('LOWER(r.location)', ':q')
                )
            )->setParameter('q', LikePattern::contains($query));
        }

        // Kommende Touren aufsteigend zuerst, danach vergangene absteigend: Fuer
        // vergangene ist der zweite Schluessel konstant, dort entscheidet der dritte.
        $qb
            ->addSelect('CASE WHEN r.dateTime >= :jetzt THEN 0 ELSE 1 END AS HIDDEN vergangen')
            ->addSelect('CASE WHEN r.dateTime >= :jetzt THEN r.dateTime ELSE :jetzt END AS HIDDEN kommend')
            ->setParameter('jetzt', \DateTime::createFromFormat('U', (string) time()))
            ->orderBy('vergangen', 'ASC')
            ->addOrderBy('kommend', 'ASC')
            ->addOrderBy('r.dateTime', 'DESC')
            ->addOrderBy('r.id', 'ASC');

        return $qb
            ->setMaxResults($maxResults)
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * Was die Sitemap von einer Tour braucht, ohne die Entitaeten zu laden.
     * Nur aktive Touren sichtbarer, nicht gesperrter Staedte (wie
     * CityRepository::findSitemapRows()). Die Adresse entsteht wie im
     * RideRouter aus Hauptslug der Stadt und Slug oder UTC-Tag der Tour.
     * Touren ohne Datum fehlen: Die Tourseite kann sie nicht darstellen.
     *
     * @return iterable<array{citySlug: ?string, rideSlug: ?string, dateTime: \DateTime, lastmod: ?\DateTime}>
     */
    public function findSitemapRows(): iterable
    {
        $query = $this->getEntityManager()->createQuery(
            'SELECT ms.slug AS citySlug, r.slug AS rideSlug, r.dateTime AS dateTime, r.updatedAt AS updatedAt, r.createdAt AS createdAt
             FROM ' . Ride::class . ' r
             JOIN r.city c
             JOIN c.mainSlug ms
             WHERE r.enabled = true
               AND (c.enabled = true OR c.enabled IS NULL)
               AND r.dateTime IS NOT NULL
               AND NOT EXISTS (SELECT b.id FROM ' . BlockedCity::class . ' b WHERE b.city = c)
             ORDER BY ms.slug ASC, r.dateTime ASC, r.id ASC'
        );

        // HYDRATE_ARRAY statt HYDRATE_SCALAR: Nur so kommen die Zeiten als
        // DateTime in UTC an und nicht als Zeichenkette.
        foreach ($query->toIterable([], AbstractQuery::HYDRATE_ARRAY) as $row) {
            yield [
                'citySlug' => $row['citySlug'],
                'rideSlug' => $row['rideSlug'],
                'dateTime' => $row['dateTime'],
                'lastmod' => $row['updatedAt'] ?? $row['createdAt'],
            ];
        }
    }
}
