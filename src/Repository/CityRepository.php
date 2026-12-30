<?php declare(strict_types=1);

namespace App\Repository;

use App\Criticalmass\Util\LikePattern;
use App\Entity\BlockedCity;
use App\Entity\City;
use App\Entity\Region;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\AbstractQuery;
use Doctrine\ORM\Query\ResultSetMappingBuilder;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

class CityRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, City::class);
    }

    public function findCitiesWithoutWikidataEntityId(): array
    {
        $builder = $this->createQueryBuilder('c');

        $builder
            ->select('c')
            ->where($builder->expr()->isNull('c.wikidataEntityId'))
            ->orderBy('c.city', 'ASC');

        $query = $builder->getQuery();

        return $query->getResult();
    }

    public function findCitiesWithWikidataEntityId(): array
    {
        $builder = $this->createQueryBuilder('c');

        $builder
            ->select('c')
            ->where($builder->expr()->isNotNull('c.wikidataEntityId'))
            ->orderBy('c.city', 'ASC');

        $query = $builder->getQuery();

        return $query->getResult();
    }

    /**
     * @deprecated
     */
    public function findCitiesWithFacebook(): array
    {
        $builder = $this->createQueryBuilder('c');

        $builder
            ->select('c')
            ->where($builder->expr()->isNotNull('c.facebook'))
            ->orderBy('c.city', 'ASC');

        $query = $builder->getQuery();

        return $query->getResult();
    }

    public function findCitiesOfRegion(Region $region): array
    {
        $builder = $this->createQueryBuilder('c');

        $builder->select('c');

        $builder
            ->where($builder->expr()->eq('c.enabled', ':enabled'))
            ->setParameter('enabled', true)
            ->andWhere($builder->expr()->eq('c.region', ':region'))
            ->setParameter('region', $region)
            ->andWhere($builder->expr()->neq('c.latitude', ':notLatitude'))
            ->setParameter('notLatitude', 0)
            ->andWhere($builder->expr()->neq('c.longitude', ':notLongitude'))
            ->setParameter('notLongitude', 0);

        $builder->orderBy('c.city', 'ASC');

        $query = $builder->getQuery();

        return $query->getResult();
    }

    public function countChildrenCitiesOfRegion(Region $region): int
    {
        $builder = $this->createQueryBuilder('c');

        $builder
            ->select('COUNT(c)')
            ->leftJoin('c.region', 'r1')
            ->leftJoin('r1.parent', 'r2')
            ->leftJoin('r2.parent', 'r3')
            ->where($builder->expr()->eq('c.enabled', ':enabled'))
            ->setParameter('enabled', true)
            ->andWhere(
                $builder->expr()->orX(
                   $builder->expr()->eq('r1', ':region1'),
                    $builder->expr()->eq('r2', ':region2'),
                    $builder->expr()->eq('r3', ':region3')
                )
            )
            ->setParameter('region1', $region)
            ->setParameter('region2', $region)
            ->setParameter('region3', $region);

        $query = $builder->getQuery();

        return (int) $query->getSingleScalarResult();
    }

    /**
     * Zaehlt die aktiven Staedte je Regionskette (Region, Eltern-, Grosselternregion)
     * in einer einzigen Abfrage. Ersetzt den COUNT je Unterregion auf den Regionsseiten.
     *
     * @return list<array{region1Id: int, region2Id: int|null, region3Id: int|null, cityCount: int|string}>
     */
    public function countEnabledCitiesByRegionChain(): array
    {
        return $this->createQueryBuilder('c')
            ->select('r1.id AS region1Id', 'r2.id AS region2Id', 'r3.id AS region3Id', 'COUNT(c.id) AS cityCount')
            ->join('c.region', 'r1')
            ->leftJoin('r1.parent', 'r2')
            ->leftJoin('r2.parent', 'r3')
            ->where('c.enabled = :enabled')
            ->setParameter('enabled', true)
            ->groupBy('r1.id')
            ->addGroupBy('r2.id')
            ->addGroupBy('r3.id')
            ->getQuery()
            ->getArrayResult();
    }

    /**
     * Nur was eine Staedtekarte zeichnet; mit Region alle Staedte darunter, bis
     * vier Ebenen hoch. 0/0 ist in diesem Bestand ein leeres Feld, kein Ort.
     *
     * @return list<array{title: ?string, latitude: float, longitude: float, slug: string}>
     */
    public function findForMap(?Region $region = null): array
    {
        $builder = $this->createQueryBuilder('c')
            ->select('c.title', 'c.latitude', 'c.longitude', 's.slug')
            ->join('c.mainSlug', 's')
            ->where('c.enabled = true')
            ->andWhere('c.latitude IS NOT NULL')
            ->andWhere('c.longitude IS NOT NULL')
            ->andWhere('c.latitude <> 0 OR c.longitude <> 0')
            ->orderBy('c.city', 'ASC')
            ->addOrderBy('c.id', 'ASC');

        if (null !== $region) {
            $builder
                ->leftJoin('c.region', 'r1')
                ->leftJoin('r1.parent', 'r2')
                ->leftJoin('r2.parent', 'r3')
                ->leftJoin('r3.parent', 'r4')
                ->andWhere('r1 = :region OR r2 = :region OR r3 = :region OR r4 = :region')
                ->setParameter('region', $region);
        }

        return $builder->getQuery()->getArrayResult();
    }

    /**
     * Initialisiert City::$slugs fuer alle uebergebenen Staedte mit einer Abfrage,
     * statt beim Serialisieren eine Abfrage je Stadt auszuloesen.
     *
     * @param array<City> $cities
     */
    public function prefetchSlugs(array $cities): void
    {
        if ([] === $cities) {
            return;
        }

        // Ergebnis wird verworfen: der Hydrator fuellt die noch leeren Collections
        // der bereits verwalteten Staedte. s.id entspricht der bisherigen Reihenfolge.
        $this->createQueryBuilder('c')
            ->select('c', 's')
            ->leftJoin('c.slugs', 's')
            ->where('c IN (:cities)')
            ->setParameter('cities', $cities)
            ->orderBy('s.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function findChildrenCitiesOfRegion(Region $region): array
    {
        $builder = $this->createQueryBuilder('city');

        $builder
            ->select('city')
            ->leftJoin('city.region', 'r1')
            ->leftJoin('r1.parent', 'r2')
            ->leftJoin('r2.parent', 'r3')
            ->where($builder->expr()->eq('city.enabled', ':enabled'))
            ->setParameter('enabled', true)
            ->andWhere(
                $builder->expr()->orX(
                    $builder->expr()->eq('r1', ':region1'),
                    $builder->expr()->eq('r2', ':region2'),
                    $builder->expr()->eq('r3', ':region3')
                )
            )
            ->setParameter('region1', $region)
            ->setParameter('region2', $region)
            ->setParameter('region3', $region);

        $query = $builder->getQuery();

        return $query->getResult();
    }

    public function findEnabledCities(): array
    {
        return $this->findCities();
    }

    /**
     * Wie findEnabledCities(), laedt aber den Haupt-Slug gleich mit — die
     * Staedteliste braucht ihn fuer jede Zeile.
     *
     * @return list<City>
     */
    public function findEnabledCitiesWithMainSlug(): array
    {
        $builder = $this->createQueryBuilder('c');

        $builder
            // Region and country (the region's parent) are shown by v2/CityList/list.html.twig;
            // without the joins every region proxy is loaded with a query of its own
            ->select('c', 's', 'r', 'rp')
            ->leftJoin('c.mainSlug', 's')
            ->leftJoin('c.region', 'r')
            ->leftJoin('r.parent', 'rp')
            ->where($builder->expr()->eq('c.enabled', ':enabled'))
            ->orderBy('c.city', 'ASC')
            ->setParameter('enabled', true);

        return $builder->getQuery()->getResult();
    }

    public function findCities(): array
    {
        $builder = $this->createQueryBuilder('c');

        $builder
            ->select('c')
            ->where($builder->expr()->eq('c.enabled', ':enabled'))
            ->orderBy('c.city', 'ASC')
            ->setParameter('enabled', true);

        $query = $builder->getQuery();

        return $query->getResult();
    }

    /**
     * Cities scoring below this are treated as inactive and disappear from
     * public lists and the frontpage; a NULL score stays visible.
     *
     * 0.01 originally hid only cities without any signal. In practice that
     * kept cities whose whole activity was a single social media post in six
     * months (score 0.03) on the frontpage. 0.10 requires roughly one post a
     * month, or a little real activity on criticalmass.in (one participation
     * alone scores 0.06). Measured 2026-10-29: of 136 cities with upcoming
     * rides above 0.01, 97 stay visible.
     */
    public const ACTIVITY_SCORE_THRESHOLD = 0.1;

    /**
     * So lange gilt eine neu angelegte Stadt nie als inaktiv — genau das
     * Messfenster des Scores, siehe City::isInactive().
     */
    public const ACTIVITY_GRACE_PERIOD = '-6 months';

    public static function activityGraceStart(\DateTimeInterface $now): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($now)->modify(self::ACTIVITY_GRACE_PERIOD);
    }

    /**
     * Schraenkt eine Abfrage auf Staedte ein, die nicht als inaktiv gelten:
     * Score ab dem Schwellwert, noch kein Score, oder juenger als die
     * Karenzzeit. Gleiche Regel wie City::isInactive() — beide zusammen aendern.
     */
    public static function addActiveCityCondition(QueryBuilder $builder, string $alias): QueryBuilder
    {
        // time() statt new DateTime(), damit ClockMock in Tests greift.
        $now = (new \DateTimeImmutable())->setTimestamp(time());

        return $builder
            ->andWhere(
                $builder->expr()->orX(
                    $builder->expr()->gte($alias . '.activityScore', ':activityThreshold'),
                    $builder->expr()->isNull($alias . '.activityScore'),
                    $builder->expr()->gt($alias . '.createdAt', ':activityGraceStart')
                )
            )
            ->setParameter('activityThreshold', self::ACTIVITY_SCORE_THRESHOLD)
            ->setParameter('activityGraceStart', \DateTime::createFromImmutable(self::activityGraceStart($now)));
    }

    /** @return list<City> */
    public function findActiveCities(): array
    {
        $builder = $this->createQueryBuilder('c');

        $builder
            ->select('c')
            ->where($builder->expr()->eq('c.enabled', ':enabled'))
            ->orderBy('c.city', 'ASC')
            ->setParameter('enabled', true);

        self::addActiveCityCondition($builder, 'c');

        $query = $builder->getQuery();

        return $query->getResult();
    }

    public function findCitiesWithBoard(): array
    {
        $builder = $this->createQueryBuilder('c');

        $builder
            ->select('c')
            ->where($builder->expr()->eq('c.enabled', ':enabled'))
            ->setParameter('enabled', true)
            ->andWhere($builder->expr()->eq('c.enableBoard', ':enableBoard'))
            ->setParameter('enableBoard', true)
            ->orderBy('c.city', 'ASC');

        $query = $builder->getQuery();

        return $query->getResult();
    }

    /**
     * Wie findCitiesWithBoard(), aber mit letztem Thema, dessen letztem Beitrag und Autor
     * fuer die Forenuebersicht; sonst kostet jede Stadt drei einzelne Abfragen.
     *
     * @return list<City>
     */
    public function findCitiesWithBoardForOverview(): array
    {
        $builder = $this->createQueryBuilder('c');

        $builder
            ->select('c', 'lt', 'lp', 'u')
            ->leftJoin('c.lastThread', 'lt')
            ->leftJoin('lt.lastPost', 'lp')
            ->leftJoin('lp.user', 'u')
            ->where($builder->expr()->eq('c.enabled', ':enabled'))
            ->setParameter('enabled', true)
            ->andWhere($builder->expr()->eq('c.enableBoard', ':enableBoard'))
            ->setParameter('enableBoard', true)
            ->orderBy('c.city', 'ASC');

        return $builder->getQuery()->getResult();
    }

    public function findForTimelineCityEditCollector(
        ?\DateTime $startDateTime = null,
        ?\DateTime $endDateTime = null,
        ?int $limit = null
    ): array {
        $builder = $this->createQueryBuilder('c');

        $builder
            ->select('c')
            // Benutzer gleich mitladen, das Timeline-Item zeigt Name und Profilbild
            ->leftJoin('c.user', 'u')
            ->addSelect('u')
            ->where($builder->expr()->isNotNull('c.updatedAt'))
            ->andWhere($builder->expr()->isNotNull('c.user'))
            ->andWhere('c.enabled IS NULL OR c.enabled = true')
            ->addOrderBy('c.updatedAt', 'DESC');

        if ($startDateTime) {
            $builder
                ->andWhere($builder->expr()->gte('c.updatedAt', ':startDateTime'))
                ->setParameter('startDateTime', $startDateTime);
        }

        if ($endDateTime) {
            $builder
                ->andWhere($builder->expr()->lte('c.updatedAt', ':endDateTime'))
                ->setParameter('endDateTime', $endDateTime);
        }

        if ($limit) {
            $builder->setMaxResults($limit);
        }

        $query = $builder->getQuery();

        return $query->getResult();
    }

    public function findForTimelineCityCreatedCollector(
        ?\DateTime $startDateTime = null,
        ?\DateTime $endDateTime = null,
        ?int $limit = null
    ): array {
        $builder = $this->createQueryBuilder('c');

        $builder
            ->select('c')
            ->leftJoin('c.user', 'u')
            ->addSelect('u')
            ->where($builder->expr()->isNull('c.updatedAt'))
            ->andWhere($builder->expr()->isNotNull('c.user'))
            ->andWhere('c.enabled IS NULL OR c.enabled = true')
            ->addOrderBy('c.createdAt', 'DESC');

        if ($startDateTime) {
            $builder
                ->andWhere($builder->expr()->gte('c.createdAt', ':startDateTime'))
                ->setParameter('startDateTime', $startDateTime);
        }

        if ($endDateTime) {
            $builder
                ->andWhere($builder->expr()->lte('c.createdAt', ':endDateTime'))
                ->setParameter('endDateTime', $endDateTime);
        }

        if ($limit) {
            $builder
                ->setMaxResults($limit);
        }

        $query = $builder->getQuery();

        return $query->getResult();
    }

    public function findCitiesBySlugList(array $slugList): array
    {
        $builder = $this->createQueryBuilder('c');

        $builder
            ->select('c')
            ->join('c.slugs', 's')
            ->where($builder->expr()->in('s.slug', ':slugList'))
            ->orderBy('c.city', 'ASC')
            ->setParameter('slugList', $slugList);

        $query = $builder->getQuery();

        return $query->getResult();
    }

    /**
     * Die Staedteliste im Footer, auf jeder Seite.
     *
     * Ohne Einwohnerzahl gehoert eine Stadt nicht hierher: PostgreSQL sortiert
     * NULL bei DESC nach vorn (MySQL nach hinten). Seit dem Umzug standen im
     * Footer deshalb Nice, Goiânia, Bratislava — 455 Staedte haben keine Zahl.
     */
    public function findPopularCities(int $limit = 10): array
    {
        $builder = $this->createQueryBuilder('c');

        // mainSlug per Fetch-Join, sonst laedt Doctrine den EAGER-Slug in einer zweiten Abfrage nach
        $builder
            ->select('c', 'ms')
            ->leftJoin('c.mainSlug', 'ms')
            ->where($builder->expr()->eq('c.enabled', ':enabled'))
            ->andWhere($builder->expr()->gt('c.cityPopulation', 0))
            ->orderBy('c.cityPopulation', 'DESC')
            ->setParameter('enabled', true)
            ->setMaxResults($limit);

        self::addActiveCityCondition($builder, 'c');

        $query = $builder->getQuery();

        return $query->getResult();
    }

    public function findNearCities(City $city, int $size = 15, float $distance = 50.0): array
    {
        if (!$city->getLatitude() || !$city->getLongitude()) {
            return [];
        }

        $em = $this->getEntityManager();

        $rsm = new ResultSetMappingBuilder($em);
        $rsm->addRootEntityFromClassMetadata(City::class, 'c');

        // ST_DWithin statt einer von Hand geschriebenen Haversine-Formel: Die
        // Bedingung nutzt den GiST-Index auf (coordinates::geography), die Formel
        // konnte das nicht — sie musste jede Zeile anfassen und durchrechnen.
        // Der Ausdruck muss dem Index gleichen (Version20261229210000); der Index
        // auf coordinates allein gilt nur fuer geometry und hilft hier nicht.
        //
        // Ueber geography gerechnet, also auf dem WGS84-Ellipsoid und in Metern;
        // die alte Formel nahm eine Kugel mit 6371 km Radius an. Die Ergebnisse
        // weichen dadurch um Bruchteile eines Prozents ab — zugunsten der neuen.
        $sql = <<<SQL
SELECT c.*
FROM city c
WHERE c.enabled = true
  AND c.id != :id
  AND c.coordinates IS NOT NULL
  AND ST_DWithin(
        c.coordinates::geography,
        ST_SetSRID(ST_MakePoint(:lon, :lat), 4326)::geography,
        :meter
      )
ORDER BY ST_Distance(
        c.coordinates::geography,
        ST_SetSRID(ST_MakePoint(:lon, :lat), 4326)::geography
      ) ASC
LIMIT :size
SQL;

        $query = $em->createNativeQuery($sql, $rsm);
        $query->setParameter('lat', $city->getLatitude());
        $query->setParameter('lon', $city->getLongitude());
        $query->setParameter('id', $city->getId());
        // Die Methode nimmt Kilometer entgegen, ST_DWithin ueber geography Meter.
        $query->setParameter('meter', $distance * 1000);
        $query->setParameter('size', $size, \Doctrine\DBAL\ParameterType::INTEGER);

        return $query->getResult();
    }

    public function searchByQuery(string $query, int $maxResults = 50): array
    {
        $qb = $this->createQueryBuilder('c');
        $expr = $qb->expr();

        $conditions = [$expr->eq('c.enabled', ':enabled')];

        $qb->setParameter('enabled', true);

        if ($query !== '') {
            // Beide Seiten kleingeschrieben vergleichen: MySQL vergleicht mit der
            // vorgegebenen Kollation ohnehin schreibungsblind, PostgreSQL dagegen
            // nicht. Ohne LOWER() faende eine Suche nach "hamburg" dort nichts.
            $likeExpr = $expr->orX(
                $expr->like('LOWER(c.city)', ':q'),
                $expr->like('LOWER(c.title)', ':q'),
                $expr->like('LOWER(c.description)', ':q'),
            );
            $conditions[] = $likeExpr;
            $suchwort = LikePattern::escape($query);
            $qb->setParameter('q', LikePattern::contains($query));

            // Wortanfang in Stadtname oder Titel vor Wortinnerem, Treffer nur in der Beschreibung zuletzt.
            $qb
                ->addSelect('CASE WHEN LOWER(c.city) LIKE :anfang OR LOWER(c.city) LIKE :wortanfang OR LOWER(c.title) LIKE :anfang OR LOWER(c.title) LIKE :wortanfang THEN 0 WHEN LOWER(c.city) LIKE :q OR LOWER(c.title) LIKE :q THEN 1 ELSE 2 END AS HIDDEN treffer')
                ->setParameter('anfang', $suchwort . '%')
                ->setParameter('wortanfang', '% ' . $suchwort . '%')
                ->orderBy('treffer', 'ASC');
        }

        $qb->where(call_user_func_array([$expr, 'andX'], $conditions))
            ->addOrderBy('c.city', 'ASC')
            ->addOrderBy('c.id', 'ASC')
            ->setMaxResults($maxResults)
        ;

        return $qb->getQuery()->getResult();
    }

    /**
     * Was die Sitemap von einer Stadt braucht, ohne die Entitaeten zu laden:
     * Hauptslug und Aenderungsdatum. Sichtbar wie bei CityVisibility (enabled
     * NULL zaehlt als eingeschaltet), ohne gesperrte Staedte: Dort steht nur
     * die Sperrseite.
     *
     * @return iterable<array{citySlug: ?string, lastmod: ?\DateTime}>
     */
    public function findSitemapRows(): iterable
    {
        $query = $this->getEntityManager()->createQuery(
            'SELECT ms.slug AS citySlug, c.updatedAt AS updatedAt, c.createdAt AS createdAt
             FROM ' . City::class . ' c
             JOIN c.mainSlug ms
             WHERE (c.enabled = true OR c.enabled IS NULL)
               AND NOT EXISTS (SELECT b.id FROM ' . BlockedCity::class . ' b WHERE b.city = c)
             ORDER BY ms.slug ASC, c.id ASC'
        );

        // HYDRATE_ARRAY statt HYDRATE_SCALAR: Nur so kommen die Zeiten als
        // DateTime in UTC an und nicht als Zeichenkette.
        foreach ($query->toIterable([], AbstractQuery::HYDRATE_ARRAY) as $row) {
            yield [
                'citySlug' => $row['citySlug'],
                'lastmod' => $row['updatedAt'] ?? $row['createdAt'],
            ];
        }
    }
}
