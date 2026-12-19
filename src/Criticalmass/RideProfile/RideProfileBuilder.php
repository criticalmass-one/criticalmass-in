<?php declare(strict_types=1);

namespace App\Criticalmass\RideProfile;

use App\Criticalmass\CriticalMaps\CriticalMapsTraceClient;
use App\Criticalmass\TrackAnalysis\TrackAnalysisProvider;
use App\Entity\Ride;
use App\Entity\Track;
use Psr\Log\LoggerInterface;

/**
 * Höhen- und Tempoprofil einer Tour aus dem mittleren ihrer Tracks (nach
 * Länge), dazu die Gruppe, die Critical Maps bei der Tour gesehen hat.
 *
 * Die Kurven stammen aus der Track-Auswertung (TrackAnalysisProvider), damit
 * Tourseite und Trackseite für denselben Track dieselben Werte zeigen und die
 * Auswertung nur einmal je Track gerechnet und gemerkt wird.
 */
class RideProfileBuilder
{
    public function __construct(
        private readonly TrackAnalysisProvider $trackAnalysisProvider,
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

        try {
            $analysis = $this->trackAnalysisProvider->analyze($track);
        } catch (\Throwable $exception) {
            $this->logger->warning('Ride profile could not be calculated', ['track' => $track->getId(), 'exception' => $exception->getMessage()]);

            return null;
        }

        $distances = $analysis?->series['distance'] ?? [];

        if (null === $analysis || count($distances) < 2) {
            return null;
        }

        $elevations = $analysis->series['elevation'] ?? [];
        $speeds = $analysis->series['speed'] ?? [];
        $points = [];

        foreach ($distances as $index => $kilometers) {
            $points[] = [(float) $kilometers, $elevations[$index] ?? null, $speeds[$index] ?? null];
        }

        return [
            'trackId' => (int) $track->getId(),
            'distanceKilometers' => round($analysis->distanceKm, 1),
            'elevationGain' => null !== $analysis->elevationGain ? (int) round($analysis->elevationGain) : null,
            'points' => $points,
        ];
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
}
