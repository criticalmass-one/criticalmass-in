<?php declare(strict_types=1);

namespace App\Criticalmass\RouteOverlay;

use App\Criticalmass\CriticalMaps\CriticalMapsTraceClient;
use App\Criticalmass\Geo\PointReduction\PointCap;
use App\Criticalmass\Router\ObjectRouterInterface;
use App\Entity\City;
use App\Entity\Ride;
use App\Entity\Track;
use App\Enum\PolylineResolution;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

/**
 * Alle Routen einer Stadt zum Übereinanderlegen: je Tour höchstens ein Track
 * (der längste) und die von Critical Maps erkannte Gruppenroute.
 */
class CityRouteOverlayProvider
{
    public const string SOURCE_TRACKS = 'tracks';
    public const string SOURCE_CRITICAL_MAPS = 'criticalmaps';

    private const string CRITICAL_MAPS_SINCE = '2025-07-01';

    /**
     * Ab dieser Laenge wird eine gespeicherte Polylinie vor der Auslieferung
     * ausgeduennt. Neue grobe Polylinien haben hoechstens
     * PolylineResolution::COARSE->maxPoints() Punkte (rund 6 Zeichen je Punkt);
     * aeltere Tracks koennen laenger sein (Fund G11).
     */
    private const int MAX_POLYLINE_LENGTH = 20_000;

    private const int CACHE_TTL = 3600;

    private readonly TagAwareCacheInterface $cache;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CriticalMapsTraceClient $criticalMapsTraceClient,
        private readonly ObjectRouterInterface $objectRouter,
        #[Autowire(service: 'cache.route_overlay')]
        ?TagAwareCacheInterface $cache = null,
    ) {
        $this->cache = $cache ?? new TagAwareAdapter(new ArrayAdapter());
    }

    /**
     * Ueber dieses Tag leert RouteOverlayCacheInvalidator das Overlay einer
     * Stadt, sobald sich einer ihrer Tracks oder eine ihrer Touren aendert.
     */
    public static function cacheTag(int $cityId): string
    {
        return 'route_overlay_city_' . $cityId;
    }

    /**
     * Unter diesem Schluessel steht der Stand einer Stadt. RouteOverlayCacheInvalidator
     * verwirft ihn mit, und lines() liest ihn vor den Tracks: Eine Berechnung, die vorher
     * begonnen hat, legt ihr Ergebnis unter dem alten Stand ab, wo es niemand mehr liest.
     */
    public static function versionKey(int $cityId): string
    {
        return 'route_overlay_version_' . $cityId;
    }

    /**
     * Die Daten der anonymen Overlay-Seite, je Stadt, Jahr und Quelle eine
     * Stunde zwischengespeichert: Vorher lud jeder Aufruf alle Tracks der Stadt
     * samt Polylinien neu (Fund G11). Aendert sich ein Track oder eine Tour der
     * Stadt, leert RouteOverlayCacheInvalidator den Eintrag sofort; die Stunde
     * gilt nur noch fuer die Critical-Maps-Spuren.
     *
     * @param list<string> $sources
     *
     * @return list<array{rideId: int, url: string, date: string, title: string, source: string, polyline: string}>
     */
    public function lines(City $city, ?int $year, array $sources): array
    {
        sort($sources);
        $version = $this->cache->get(self::versionKey((int) $city->getId()), static fn (): string => bin2hex(random_bytes(8)));
        $key = sprintf('route_overlay_%d_%s_%s_%s', (int) $city->getId(), $version, $year ?? 'all', implode('-', $sources));

        return $this->cache->get($key, function (ItemInterface $item) use ($city, $year, $sources): array {
            $item->expiresAfter(self::CACHE_TTL);
            $item->tag(self::cacheTag((int) $city->getId()));

            return $this->computeLines($city, $year, $sources);
        });
    }

    /**
     * @param list<string> $sources
     *
     * @return list<array{rideId: int, url: string, date: string, title: string, source: string, polyline: string}>
     */
    private function computeLines(City $city, ?int $year, array $sources): array
    {
        $timezone = new \DateTimeZone($city->getTimezone() ?: 'Europe/Berlin');
        [$start, $end] = $this->bounds($year, $timezone);

        $lines = [];

        if (in_array(self::SOURCE_TRACKS, $sources, true)) {
            foreach ($this->longestTrackPerRide($city, $start, $end) as $track) {
                $polyline = $track->getPolylineString(PolylineResolution::COARSE);

                if ($polyline) {
                    $lines[] = $this->line($track->getRide(), self::SOURCE_TRACKS, self::bounded($polyline), $timezone);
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
            ->andWhere('r.dateTime IS NOT NULL')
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
            if (null === $ride->getDateTime() || ($start && $end && ($ride->getDateTime() < $start || $ride->getDateTime() >= $end))) {
                continue;
            }

            $lines[] = $this->line($ride, self::SOURCE_CRITICAL_MAPS, self::bounded((string) $traces[$ride->getId()]->routePolyline), $timezone);
        }

        return $lines;
    }

    /**
     * Duennt eine zu lange Polylinie auf PolylineResolution::COARSE->maxPoints() aus.
     */
    public static function bounded(string $polyline): string
    {
        if (\strlen($polyline) <= self::MAX_POLYLINE_LENGTH) {
            return $polyline;
        }

        $points = \Polyline::pair(\Polyline::decode($polyline));

        return \Polyline::encode(PointCap::cap($points, PolylineResolution::COARSE->maxPoints()));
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
