<?php declare(strict_types=1);

namespace App\Criticalmass\RouteOverlay;

use App\Criticalmass\CriticalMaps\CriticalMapsTraceClient;
use App\Criticalmass\Router\ObjectRouterInterface;
use App\Entity\City;
use App\Entity\Ride;
use App\Entity\Track;
use App\Enum\PolylineResolution;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Alle Routen einer Stadt zum Übereinanderlegen: je Tour höchstens ein Track
 * (der längste) und die von Critical Maps erkannte Gruppenroute.
 */
class CityRouteOverlayProvider
{
    public const string SOURCE_TRACKS = 'tracks';
    public const string SOURCE_CRITICAL_MAPS = 'criticalmaps';

    private const string CRITICAL_MAPS_SINCE = '2025-07-01';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CriticalMapsTraceClient $criticalMapsTraceClient,
        private readonly ObjectRouterInterface $objectRouter,
    ) {
    }

    /**
     * @param list<string> $sources
     *
     * @return list<array{rideId: int, url: string, date: string, title: string, source: string, polyline: string}>
     */
    public function lines(City $city, ?int $year, array $sources): array
    {
        $timezone = new \DateTimeZone($city->getTimezone() ?: 'Europe/Berlin');
        [$start, $end] = $this->bounds($year, $timezone);

        $lines = [];

        if (in_array(self::SOURCE_TRACKS, $sources, true)) {
            foreach ($this->longestTrackPerRide($city, $start, $end) as $track) {
                $polyline = $track->getPolylineString(PolylineResolution::COARSE);

                if ($polyline) {
                    $lines[] = $this->line($track->getRide(), self::SOURCE_TRACKS, $polyline, $timezone);
                }
            }
        }

        if (in_array(self::SOURCE_CRITICAL_MAPS, $sources, true)) {
            $lines = [...$lines, ...$this->criticalMapsLines($city, $start, $end, $timezone)];
        }

        return $lines;
    }

    /**
     * @return array{?\DateTimeImmutable, ?\DateTimeImmutable} UTC-Grenzen des Ortsjahres, ohne Jahr beide null
     */
    private function bounds(?int $year, \DateTimeZone $timezone): array
    {
        if (null === $year) {
            return [null, null];
        }

        $utc = new \DateTimeZone('UTC');

        return [
            (new \DateTimeImmutable(sprintf('%d-01-01', $year), $timezone))->setTimezone($utc),
            (new \DateTimeImmutable(sprintf('%d-01-01', $year + 1), $timezone))->setTimezone($utc),
        ];
    }

    /**
     * @return list<Track>
     */
    private function longestTrackPerRide(City $city, ?\DateTimeImmutable $start, ?\DateTimeImmutable $end): array
    {
        $builder = $this->entityManager->createQueryBuilder()
            ->select('t', 'r', 'p')
            ->from(Track::class, 't')
            ->join('t.ride', 'r')
            ->join('t.trackPolylines', 'p', 'WITH', 'p.resolution = :resolution')
            ->where('r.city = :city')
            ->andWhere('r.enabled = true')
            ->andWhere('t.enabled = true')
            ->andWhere('t.deleted = false')
            ->setParameter('city', $city)
            ->setParameter('resolution', PolylineResolution::COARSE->value)
            ->orderBy('r.dateTime', 'ASC')
            // PostgreSQL sortiert NULL bei DESC nach vorn; ein Track ohne Länge darf nicht gewinnen.
            ->addSelect('COALESCE(t.distance, 0) AS HIDDEN trackLength')
            ->addOrderBy('trackLength', 'DESC')
            ->addOrderBy('t.id', 'ASC');

        if ($start && $end) {
            $builder
                ->andWhere('r.dateTime >= :start')
                ->andWhere('r.dateTime < :end')
                ->setParameter('start', \DateTime::createFromImmutable($start))
                ->setParameter('end', \DateTime::createFromImmutable($end));
        }

        $longest = [];

        // Je Tour zuerst der längste Track (Sortierung oben), weitere bleiben weg.
        /** @var Track $track */
        foreach ($builder->getQuery()->getResult() as $track) {
            $longest[$track->getRide()->getId()] ??= $track;
        }

        return array_values($longest);
    }

    /**
     * @return list<array{rideId: int, url: string, date: string, title: string, source: string, polyline: string}>
     */
    private function criticalMapsLines(City $city, ?\DateTimeImmutable $start, ?\DateTimeImmutable $end, \DateTimeZone $timezone): array
    {
        $since = new \DateTimeImmutable(self::CRITICAL_MAPS_SINCE);
        $from = $start && $start > $since ? $start : $since;
        $until = $end ? $end->modify('-1 day') : new \DateTimeImmutable('today', $timezone);

        if ($from > $until) {
            return [];
        }

        $traces = array_filter(
            $this->criticalMapsTraceClient->cityTraces($city, $from, $until),
            static fn ($trace): bool => $trace->confirmed && null !== $trace->routePolyline,
        );

        if (!$traces) {
            return [];
        }

        /** @var list<Ride> $rides */
        $rides = $this->entityManager->getRepository(Ride::class)->findBy(['id' => array_keys($traces), 'city' => $city, 'enabled' => true]);
        $lines = [];

        foreach ($rides as $ride) {
            if ($start && $end && ($ride->getDateTime() < $start || $ride->getDateTime() >= $end)) {
                continue;
            }

            $lines[] = $this->line($ride, self::SOURCE_CRITICAL_MAPS, (string) $traces[$ride->getId()]->routePolyline, $timezone);
        }

        return $lines;
    }

    /**
     * @return array{rideId: int, url: string, date: string, title: string, source: string, polyline: string}
     */
    private function line(Ride $ride, string $source, string $polyline, \DateTimeZone $timezone): array
    {
        return [
            'rideId' => (int) $ride->getId(),
            'url' => $this->objectRouter->generate($ride),
            'date' => \DateTimeImmutable::createFromInterface($ride->getDateTime())->setTimezone($timezone)->format('d.m.Y'),
            'title' => (string) $ride->getTitle(),
            'source' => $source,
            'polyline' => $polyline,
        ];
    }
}
