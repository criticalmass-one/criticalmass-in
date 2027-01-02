<?php declare(strict_types=1);

namespace App\Criticalmass\YearReview;

use App\Criticalmass\CriticalMaps\CriticalMapsTraceClient;
use App\Entity\City;
use App\Entity\Photo;
use App\Entity\Ride;
use App\Entity\Track;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Raster Jahre × Monate (Ortszeit der Stadt) mit mehreren Kennzahlen je Zelle,
 * wie der Kalender in VeloViewers Übersicht.
 */
class CityMonthGridBuilder
{
    public const string RIDES = 'rides';
    public const string DEVICES = 'devices';
    public const string ESTIMATE = 'estimate';
    public const string PHOTOS = 'photos';
    public const string TRACKS = 'tracks';

    public const array METRICS = [self::RIDES, self::DEVICES, self::ESTIMATE, self::PHOTOS, self::TRACKS];

    /** Critical Maps speichert Positionen erst seit Juli 2025; davor gibt es nichts abzufragen. */
    private const string CRITICAL_MAPS_SINCE = '2025-07-01';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CriticalMapsTraceClient $criticalMapsTraceClient,
    ) {
    }

    /**
     * @return array<int, array<int, array<string, int>>> Jahr → Monat (1–12) → Kennzahl → Wert, Jahre absteigend
     */
    public function build(City $city): array
    {
        $timezone = new \DateTimeZone($city->getTimezone() ?: 'Europe/Berlin');

        /** @var list<Ride> $rides */
        $rides = $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(Ride::class, 'r')
            ->where('r.city = :city')
            ->andWhere('r.enabled = true')
            ->andWhere('r.dateTime IS NOT NULL')
            ->setParameter('city', $city)
            ->getQuery()
            ->getResult();

        if (!$rides) {
            return [];
        }

        /** @var array<int, array{int, int}> $monthOfRide Tour-ID → [Jahr, Monat] */
        $monthOfRide = [];
        $grid = [];

        foreach ($rides as $ride) {
            $local = \DateTimeImmutable::createFromInterface($ride->getDateTime())->setTimezone($timezone);
            $year = (int) $local->format('Y');
            $month = (int) $local->format('n');
            $monthOfRide[$ride->getId()] = [$year, $month];

            if (!isset($grid[$year])) {
                $grid[$year] = array_fill(1, 12, array_fill_keys(self::METRICS, 0));
            }

            ++$grid[$year][$month][self::RIDES];
            $grid[$year][$month][self::ESTIMATE] = max($grid[$year][$month][self::ESTIMATE], (int) $ride->getEstimatedParticipants());
        }

        foreach ([self::PHOTOS => Photo::class, self::TRACKS => Track::class] as $metric => $entityClass) {
            foreach ($this->countPerRide($entityClass, $city) as $rideId => $count) {
                if (isset($monthOfRide[$rideId])) {
                    [$year, $month] = $monthOfRide[$rideId];
                    $grid[$year][$month][$metric] += $count;
                }
            }
        }

        $since = new \DateTimeImmutable(self::CRITICAL_MAPS_SINCE);
        $today = new \DateTimeImmutable('today', $timezone);

        if ($today >= $since) {
            foreach ($this->criticalMapsTraceClient->cityTraces($city, $since, $today) as $rideId => $trace) {
                if ($trace->confirmed && isset($monthOfRide[$rideId])) {
                    [$year, $month] = $monthOfRide[$rideId];
                    $grid[$year][$month][self::DEVICES] += $trace->deviceCount;
                }
            }
        }

        krsort($grid);

        return $grid;
    }

    /**
     * @param array<int, array<int, array<string, int>>> $grid
     *
     * @return array<string, int> Kennzahl → Höchstwert einer Zelle
     */
    public static function maxima(array $grid): array
    {
        $maxima = array_fill_keys(self::METRICS, 0);

        foreach ($grid as $months) {
            foreach ($months as $values) {
                foreach ($values as $metric => $value) {
                    $maxima[$metric] = max($maxima[$metric], $value);
                }
            }
        }

        return $maxima;
    }

    /**
     * @param class-string $entityClass
     *
     * @return array<int, int> Tour-ID → Anzahl sichtbarer Einträge
     */
    private function countPerRide(string $entityClass, City $city): array
    {
        $rows = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(e.ride) AS rideId, COUNT(e.id) AS amount')
            ->from($entityClass, 'e')
            ->join('e.ride', 'r')
            ->where('r.city = :city')
            ->andWhere('e.enabled = true')
            ->andWhere('e.deleted = false')
            ->groupBy('e.ride')
            ->setParameter('city', $city)
            ->getQuery()
            ->getArrayResult();

        $counts = [];

        foreach ($rows as $row) {
            $counts[(int) $row['rideId']] = (int) $row['amount'];
        }

        return $counts;
    }
}
