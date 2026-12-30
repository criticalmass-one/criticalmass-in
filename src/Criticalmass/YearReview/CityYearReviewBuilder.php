<?php declare(strict_types=1);

namespace App\Criticalmass\YearReview;

use App\Criticalmass\CriticalMaps\CriticalMapsTraceClient;
use App\Entity\City;
use App\Entity\Photo;
use App\Entity\Ride;
use App\Entity\Track;
use App\Entity\Weather;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Stellt den Jahresrückblick einer Stadt zusammen. Das Jahr ist das
 * Kalenderjahr in der Zeitzone der Stadt; `ride.dateTime` ist UTC.
 */
class CityYearReviewBuilder
{
    private const int SAMPLE_PHOTOS = 6;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CriticalMapsTraceClient $criticalMapsTraceClient,
    ) {
    }

    /**
     * Jahre (Ortszeit), in denen die Stadt Touren hatte — auch abgesagte.
     *
     * @return list<int>
     */
    public function yearsWithRides(City $city): array
    {
        $timezone = $this->timezone($city);
        $dateTimes = $this->entityManager->createQueryBuilder()
            ->select('r.dateTime')
            ->from(Ride::class, 'r')
            ->where('r.city = :city')
            ->andWhere('r.dateTime IS NOT NULL')
            ->setParameter('city', $city)
            ->getQuery()
            ->getSingleColumnResult();

        $years = [];
        $utc = new \DateTimeZone('UTC');

        // Die Spaltenabfrage liefert je nach Treiber Zeichenketten statt DateTime; gespeichert ist UTC.
        foreach ($dateTimes as $dateTime) {
            $value = $dateTime instanceof \DateTimeInterface
                ? \DateTimeImmutable::createFromInterface($dateTime)
                : new \DateTimeImmutable((string) $dateTime, $utc);

            $years[(int) $value->setTimezone($timezone)->format('Y')] = true;
        }

        $years = array_keys($years);
        sort($years);

        return $years;
    }

    public function build(City $city, int $year): ?CityYearReview
    {
        $years = $this->yearsWithRides($city);

        if (!in_array($year, $years, true)) {
            return null;
        }

        $timezone = $this->timezone($city);
        $utc = new \DateTimeZone('UTC');
        $start = (new \DateTimeImmutable(sprintf('%d-01-01 00:00:00', $year), $timezone))->setTimezone($utc);
        $end = (new \DateTimeImmutable(sprintf('%d-01-01 00:00:00', $year + 1), $timezone))->setTimezone($utc);

        /** @var list<Ride> $allRides */
        $allRides = $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(Ride::class, 'r')
            ->where('r.city = :city')
            ->andWhere('r.dateTime >= :start')
            ->andWhere('r.dateTime < :end')
            ->setParameter('city', $city)
            ->setParameter('start', \DateTime::createFromImmutable($start))
            ->setParameter('end', \DateTime::createFromImmutable($end))
            ->orderBy('r.dateTime', 'ASC')
            ->addOrderBy('r.id', 'ASC')
            ->getQuery()
            ->getResult();

        $rides = array_values(array_filter($allRides, static fn (Ride $ride): bool => $ride->isEnabled()));
        $ridesById = [];

        foreach ($rides as $ride) {
            $ridesById[$ride->getId()] = $ride;
        }

        $ridesPerMonth = array_fill(1, 12, 0);

        foreach ($rides as $ride) {
            ++$ridesPerMonth[(int) \DateTimeImmutable::createFromInterface($ride->getDateTime())->setTimezone($timezone)->format('n')];
        }

        [$criticalMapsRides, $criticalMapsDevices, $mostDevices, $groupRouteKilometers, $longestGroupRoute] = $this->criticalMaps($city, $year, $ridesById);
        [$warmest, $coldest, $wettest] = $this->weather($ridesById);

        return new CityYearReview(
            city: $city,
            year: $year,
            rides: $rides,
            cancelledRides: count($allRides) - count($rides),
            ridesPerMonth: $ridesPerMonth,
            longestMonthStreak: $this->longestStreak($ridesPerMonth),
            criticalMapsRides: $criticalMapsRides,
            criticalMapsDevices: $criticalMapsDevices,
            mostDevices: $mostDevices,
            groupRouteKilometers: $groupRouteKilometers,
            longestGroupRoute: $longestGroupRoute,
            mostEstimatedParticipants: $this->mostEstimatedParticipants($rides),
            warmest: $warmest,
            coldest: $coldest,
            wettest: $wettest,
            photoCount: $this->countVisible(Photo::class, $ridesById),
            samplePhotos: $this->samplePhotos($ridesById),
            trackCount: $this->countVisible(Track::class, $ridesById),
            years: $years,
        );
    }

    /**
     * @param array<int, int> $ridesPerMonth
     */
    private function longestStreak(array $ridesPerMonth): int
    {
        $longest = 0;
        $current = 0;

        foreach ($ridesPerMonth as $count) {
            $current = $count > 0 ? $current + 1 : 0;
            $longest = max($longest, $current);
        }

        return $longest;
    }

    /**
     * @param array<int, Ride> $ridesById
     *
     * @return array{int, int, ?RideHighlight, float, ?RideHighlight}
     */
    private function criticalMaps(City $city, int $year, array $ridesById): array
    {
        if (!$ridesById) {
            return [0, 0, null, 0.0, null];
        }

        // Einen Tag Rand auf beiden Seiten: Critical Maps zählt UTC-Tage, das Jahr hier ist Ortszeit.
        $traces = $this->criticalMapsTraceClient->cityTraces(
            $city,
            new \DateTimeImmutable(sprintf('%d-12-31', $year - 1)),
            new \DateTimeImmutable(sprintf('%d-01-01', $year + 1)),
        );

        $confirmedRides = 0;
        $devices = 0;
        $meters = 0;
        $mostDevices = null;
        $longestRoute = null;

        foreach ($traces as $rideId => $trace) {
            if (!$trace->confirmed || !isset($ridesById[$rideId])) {
                continue;
            }

            ++$confirmedRides;
            $devices += $trace->deviceCount;
            $meters += $trace->routeLengthMeters ?? 0;

            if (null === $mostDevices || $trace->deviceCount > $mostDevices->value) {
                $mostDevices = new RideHighlight($ridesById[$rideId], $trace->deviceCount);
            }

            $kilometers = ($trace->routeLengthMeters ?? 0) / 1000;

            if ($kilometers > 0 && (null === $longestRoute || $kilometers > $longestRoute->value)) {
                $longestRoute = new RideHighlight($ridesById[$rideId], round($kilometers, 1));
            }
        }

        return [$confirmedRides, $devices, $mostDevices, round($meters / 1000, 1), $longestRoute];
    }

    /**
     * @param list<Ride> $rides
     */
    private function mostEstimatedParticipants(array $rides): ?RideHighlight
    {
        $highlight = null;

        foreach ($rides as $ride) {
            $participants = $ride->getEstimatedParticipants();

            if ($participants && (null === $highlight || $participants > $highlight->value)) {
                $highlight = new RideHighlight($ride, $participants);
            }
        }

        return $highlight;
    }

    /**
     * Letzter Wetterabruf je Tour; Temperatur am Abend, weil die Touren abends starten.
     *
     * @param array<int, Ride> $ridesById
     *
     * @return array{?RideHighlight, ?RideHighlight, ?RideHighlight}
     */
    private function weather(array $ridesById): array
    {
        if (!$ridesById) {
            return [null, null, null];
        }

        /** @var list<Weather> $weathers */
        $weathers = $this->entityManager->createQueryBuilder()
            ->select('w')
            ->from(Weather::class, 'w')
            ->where('w.ride IN (:rides)')
            ->andWhere('w.creationDateTime = (SELECT MAX(w2.creationDateTime) FROM ' . Weather::class . ' w2 WHERE w2.ride = w.ride)')
            ->setParameter('rides', array_keys($ridesById))
            ->getQuery()
            ->getResult();

        $warmest = $coldest = $wettest = null;

        foreach ($weathers as $weather) {
            $ride = $ridesById[$weather->getRide()?->getId()] ?? null;
            $temperature = $weather->getTemperatureEvening();

            if (null === $ride || $weather->isFromNullIsland()) {
                continue;
            }

            if (null !== $temperature) {
                if (null === $warmest || $temperature > $warmest->value) {
                    $warmest = new RideHighlight($ride, round($temperature, 1));
                }

                if (null === $coldest || $temperature < $coldest->value) {
                    $coldest = new RideHighlight($ride, round($temperature, 1));
                }
            }

            $precipitation = $weather->getPrecipitation();

            if ($precipitation && (null === $wettest || $precipitation > $wettest->value)) {
                $wettest = new RideHighlight($ride, round($precipitation, 1));
            }
        }

        return [$warmest, $coldest, $wettest];
    }

    /**
     * @param class-string     $entityClass Photo oder Track
     * @param array<int, Ride> $ridesById
     */
    private function countVisible(string $entityClass, array $ridesById): int
    {
        if (!$ridesById) {
            return 0;
        }

        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(e.id)')
            ->from($entityClass, 'e')
            ->where('e.ride IN (:rides)')
            ->andWhere('e.enabled = true')
            ->andWhere('e.deleted = false')
            ->setParameter('rides', array_keys($ridesById))
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Das erste sichtbare Foto der Touren mit den meisten Fotos.
     *
     * @param array<int, Ride> $ridesById
     *
     * @return list<Photo>
     */
    private function samplePhotos(array $ridesById): array
    {
        if (!$ridesById) {
            return [];
        }

        $firstPhotoIds = $this->entityManager->createQueryBuilder()
            ->select('MIN(p.id) AS photoId, COUNT(p.id) AS photoCount')
            ->from(Photo::class, 'p')
            ->join('p.ride', 'r')
            ->where('p.ride IN (:rides)')
            ->andWhere('p.enabled = true')
            ->andWhere('p.deleted = false')
            // Rueckblick ist oeffentlich und zeigt Vorschaubilder (F27).
            ->andWhere('r.restrictedPhotoAccess = false OR r.restrictedPhotoAccess IS NULL')
            ->groupBy('p.ride')
            ->orderBy('photoCount', 'DESC')
            ->addOrderBy('photoId', 'ASC')
            ->setParameter('rides', array_keys($ridesById))
            ->setMaxResults(self::SAMPLE_PHOTOS)
            ->getQuery()
            ->getArrayResult();

        $ids = array_map(static fn (array $row): int => (int) $row['photoId'], $firstPhotoIds);

        if (!$ids) {
            return [];
        }

        /** @var list<Photo> $photos */
        $photos = $this->entityManager->createQueryBuilder()
            ->select('p', 'u')
            ->from(Photo::class, 'p')
            ->leftJoin('p.user', 'u')
            ->where('p.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();
        usort($photos, static fn (Photo $a, Photo $b): int => array_search($a->getId(), $ids, true) <=> array_search($b->getId(), $ids, true));

        return $photos;
    }

    private function timezone(City $city): \DateTimeZone
    {
        return new \DateTimeZone($city->getTimezone() ?: 'Europe/Berlin');
    }
}
