<?php declare(strict_types=1);

namespace App\Criticalmass\RideProfile;

use App\Criticalmass\CriticalMaps\CriticalMapsTraceClient;
use App\Criticalmass\Geo\GpxService\GpxServiceInterface;
use App\Entity\Ride;
use App\Entity\Track;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Höhen- und Tempoprofil einer Tour aus dem mittleren ihrer Tracks (nach
 * Länge), dazu die Gruppe, die Critical Maps bei der Tour gesehen hat.
 */
class RideProfileBuilder
{
    private const int MAX_POINTS = 300;
    private const int CACHE_TTL = 30 * 24 * 3600;
    /** Höhenänderungen unter dieser Schwelle sind GPS-Rauschen und zählen nicht als Anstieg. */
    private const float ELEVATION_NOISE_METERS = 2.0;
    /** Darüber ist ein Abschnitt ein GPS-Sprung, kein Fahrrad. */
    private const float MAX_PLAUSIBLE_SPEED = 60.0;

    public function __construct(
        private readonly GpxServiceInterface $gpxService,
        private readonly CacheInterface $cache,
        private readonly CriticalMapsTraceClient $criticalMapsTraceClient,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return array{profile: ?array<string, mixed>, criticalMaps: ?array{devices: int, routeKilometers: ?float}}
     */
    public function build(Ride $ride): array
    {
        return [
            'profile' => $this->profile($ride),
            'criticalMaps' => $this->criticalMaps($ride),
        ];
    }

    /**
     * @return ?array{trackId: int, distanceKilometers: float, elevationGain: ?int, points: list<array{float, ?float, ?float}>}
     */
    private function profile(Ride $ride): ?array
    {
        $track = $this->medianTrack($ride);

        if (null === $track) {
            return null;
        }

        $key = sprintf('ride_profile_track_%d_%s', $track->getId(), $track->getUpdatedAt()?->format('U') ?? '0');

        try {
            return $this->cache->get($key, function (ItemInterface $item) use ($track): ?array {
                $item->expiresAfter(self::CACHE_TTL);

                return $this->calculate($track);
            });
        } catch (\Throwable $exception) {
            $this->logger->warning('Ride profile could not be calculated', ['track' => $track->getId(), 'exception' => $exception->getMessage()]);

            return null;
        }
    }

    private function medianTrack(Ride $ride): ?Track
    {
        $tracks = array_values(array_filter(
            $ride->getTracks()->toArray(),
            static fn (Track $track): bool => $track->getEnabled() && !$track->getDeleted() && $track->getTrackFilename() && $track->getDistance(),
        ));

        if (!$tracks) {
            return null;
        }

        usort($tracks, static fn (Track $a, Track $b): int => [$a->getDistance(), $a->getId()] <=> [$b->getDistance(), $b->getId()]);

        return $tracks[intdiv(count($tracks) - 1, 2)];
    }

    /**
     * @return ?array{trackId: int, distanceKilometers: float, elevationGain: ?int, points: list<array{float, ?float, ?float}>}
     */
    private function calculate(Track $track): ?array
    {
        $points = $this->gpxService->getPointsInRange($track);

        if (count($points) < 2) {
            return null;
        }

        $step = max(1, (int) ceil(count($points) / self::MAX_POINTS));
        $sampled = [];

        foreach ($points as $index => $point) {
            if (0 === $index % $step || $index === count($points) - 1) {
                $sampled[] = $point;
            }
        }

        $distance = 0.0;
        $gain = 0.0;
        $hasElevation = false;
        $lastElevation = null;
        $rows = [];
        $previous = null;

        foreach ($sampled as $point) {
            $speed = null;

            if (null !== $previous) {
                $segment = $this->haversine((float) $previous->latitude, (float) $previous->longitude, (float) $point->latitude, (float) $point->longitude);
                $distance += $segment;

                if ($previous->time instanceof \DateTimeInterface && $point->time instanceof \DateTimeInterface) {
                    $seconds = $point->time->getTimestamp() - $previous->time->getTimestamp();

                    if ($seconds > 0) {
                        $speed = $segment / ($seconds / 3600);
                        $speed = $speed <= self::MAX_PLAUSIBLE_SPEED ? round($speed, 1) : null;
                    }
                }
            }

            $elevation = is_numeric($point->elevation) ? (float) $point->elevation : null;

            if (null !== $elevation) {
                $hasElevation = true;

                if (null === $lastElevation) {
                    $lastElevation = $elevation;
                } elseif (abs($elevation - $lastElevation) >= self::ELEVATION_NOISE_METERS) {
                    $gain += max(0.0, $elevation - $lastElevation);
                    $lastElevation = $elevation;
                }
            }

            $rows[] = [round($distance, 2), null !== $elevation ? round($elevation, 1) : null, $speed];
            $previous = $point;
        }

        return [
            'trackId' => (int) $track->getId(),
            'distanceKilometers' => round($distance, 1),
            'elevationGain' => $hasElevation ? (int) round($gain) : null,
            'points' => $rows,
        ];
    }

    /**
     * @return ?array{devices: int, routeKilometers: ?float}
     */
    private function criticalMaps(Ride $ride): ?array
    {
        $city = $ride->getCity();

        if (null === $city || null === $ride->getDateTime() || null === $ride->getId()) {
            return null;
        }

        $day = \DateTimeImmutable::createFromInterface($ride->getDateTime())->setTimezone(new \DateTimeZone('UTC'));
        $trace = $this->criticalMapsTraceClient->cityTraces($city, $day, $day)[$ride->getId()] ?? null;

        if (null === $trace || !$trace->confirmed) {
            return null;
        }

        return [
            'devices' => $trace->deviceCount,
            'routeKilometers' => null !== $trace->routeLengthMeters ? round($trace->routeLengthMeters / 1000, 1) : null,
        ];
    }

    private function haversine(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $earthRadius = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;

        return 2 * $earthRadius * asin(min(1.0, sqrt($a)));
    }
}
