<?php declare(strict_types=1);

namespace App\Criticalmass\PlannedRoute;

use phpGPX\Models\GpxFile;
use phpGPX\Models\Point;

/**
 * Liest den Verlauf einer Route aus einem GPX: den Track mit den meisten Punkten, alle
 * Segmente hintereinander, und ohne Track die Route (`<rte>`) mit den meisten Punkten.
 *
 * Anders als bei Aufzeichnungen braucht kein Punkt eine Zeit, und sortiert wird nicht —
 * es gilt die Reihenfolge der Datei. Planer schreiben oft beides in eine Datei, eine
 * kurze `<rte>` mit den Abbiegepunkten und den vollen `<trk>`; der Track geht deshalb vor.
 */
class RoutePointReader
{
    /** Höhen außerhalb dieses Bereichs sind Messfehler oder Platzhalter. */
    private const float MIN_ELEVATION = -500.0;
    private const float MAX_ELEVATION = 9000.0;

    public function read(GpxFile $gpxFile): ParsedRoute
    {
        $best = [];
        $name = null;

        foreach ($gpxFile->tracks as $track) {
            $points = [];

            foreach ($track->segments as $segment) {
                foreach ($segment->points as $point) {
                    $routePoint = $this->routePoint($point);

                    if (null !== $routePoint) {
                        $points[] = $routePoint;
                    }
                }
            }

            if (count($points) > count($best)) {
                $best = $points;
                $name = $track->name;
            }
        }

        if (count($best) < 2) {
            foreach ($gpxFile->routes as $route) {
                $points = [];

                foreach ($route->points as $point) {
                    $routePoint = $this->routePoint($point);

                    if (null !== $routePoint) {
                        $points[] = $routePoint;
                    }
                }

                if (count($points) > count($best)) {
                    $best = $points;
                    $name = $route->name;
                }
            }
        }

        return new ParsedRoute(self::text($name) ?? self::text($gpxFile->metadata?->name), $best);
    }

    private function routePoint(?Point $point): ?RoutePoint
    {
        if (null === $point || null === $point->latitude || null === $point->longitude) {
            return null;
        }

        $latitude = (float) $point->latitude;
        $longitude = (float) $point->longitude;

        if (!is_finite($latitude) || !is_finite($longitude) || abs($latitude) > 90.0 || abs($longitude) > 180.0) {
            return null;
        }

        // 0/0 ist kein Ort einer Route, sondern der Platzhalter von Geräten ohne Empfang.
        if (0.0 === $latitude && 0.0 === $longitude) {
            return null;
        }

        $elevation = null !== $point->elevation ? (float) $point->elevation : null;

        if (null !== $elevation && (!is_finite($elevation) || $elevation < self::MIN_ELEVATION || $elevation > self::MAX_ELEVATION)) {
            $elevation = null;
        }

        return new RoutePoint($latitude, $longitude, null !== $elevation ? round($elevation, 1) : null);
    }

    private static function text(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim((string) preg_replace('/\s+/u', ' ', $value));

        return '' !== $value ? $value : null;
    }
}
