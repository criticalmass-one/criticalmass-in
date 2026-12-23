<?php declare(strict_types=1);

namespace App\Criticalmass\PlannedRoute;

/**
 * Rechnet mit Routenverläufen: Länge, Anstieg und die Übersetzung zwischen Punktliste
 * und dem, was in der Zeile steht (kodierte Polylinie plus Höhenliste).
 */
final class RouteGeometry
{
    private const float EARTH_RADIUS_METERS = 6_371_000.0;

    /** Höhenänderungen unter dieser Schwelle sind Rauschen — wie im TrackAnalyzer. */
    private const float ELEVATION_THRESHOLD_METERS = 3.0;

    public static function meters(RoutePoint $a, RoutePoint $b): float
    {
        $latitudeA = deg2rad($a->latitude);
        $latitudeB = deg2rad($b->latitude);
        $h = sin(($latitudeB - $latitudeA) / 2) ** 2
            + cos($latitudeA) * cos($latitudeB) * sin(deg2rad($b->longitude - $a->longitude) / 2) ** 2;

        return 2 * self::EARTH_RADIUS_METERS * asin(min(1.0, sqrt($h)));
    }

    /**
     * @param list<RoutePoint> $points
     */
    public static function distanceKm(array $points): float
    {
        $meters = 0.0;

        for ($index = 1, $count = count($points); $index < $count; ++$index) {
            $meters += self::meters($points[$index - 1], $points[$index]);
        }

        return $meters / 1000;
    }

    /**
     * Summe der Anstiege in Metern; null, wenn kein Punkt eine Höhe hat.
     *
     * @param list<RoutePoint> $points
     */
    public static function elevationGain(array $points): ?float
    {
        $reference = null;
        $gain = 0.0;

        foreach ($points as $point) {
            if (null === $point->elevation) {
                continue;
            }

            if (null === $reference) {
                $reference = $point->elevation;

                continue;
            }

            $difference = $point->elevation - $reference;

            if ($difference >= self::ELEVATION_THRESHOLD_METERS) {
                $gain += $difference;
                $reference = $point->elevation;
            } elseif ($difference <= -self::ELEVATION_THRESHOLD_METERS) {
                $reference = $point->elevation;
            }
        }

        return null !== $reference ? $gain : null;
    }

    /**
     * @param list<RoutePoint> $points
     */
    public static function encodePolyline(array $points): string
    {
        return \Polyline::encode(array_map(static fn (RoutePoint $point): array => [$point->latitude, $point->longitude], $points));
    }

    /**
     * Ein Wert je Punkt, oder null, wenn kein Punkt eine Höhe hat.
     *
     * @param list<RoutePoint> $points
     *
     * @return list<float|null>|null
     */
    public static function elevations(array $points): ?array
    {
        $elevations = array_map(static fn (RoutePoint $point): ?float => $point->elevation, $points);

        return [] !== array_filter($elevations, static fn (?float $elevation): bool => null !== $elevation) ? $elevations : null;
    }

    /**
     * Passt die Höhenliste nicht zur Polylinie, gilt die Route als ohne Höhen — lieber
     * keine als die falsche am falschen Punkt.
     *
     * @param array<mixed>|null $elevations
     *
     * @return list<RoutePoint>
     */
    public static function decode(string $polyline, ?array $elevations = null): array
    {
        if ('' === $polyline) {
            return [];
        }

        $pairs = \Polyline::pair(\Polyline::decode($polyline));
        $elevations = null !== $elevations && count($elevations) === count($pairs) ? array_values($elevations) : null;
        $points = [];

        foreach ($pairs as $index => $pair) {
            $elevation = $elevations[$index] ?? null;
            $points[] = new RoutePoint((float) $pair[0], (float) $pair[1], is_numeric($elevation) ? (float) $elevation : null);
        }

        return $points;
    }
}
