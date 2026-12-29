<?php declare(strict_types=1);

namespace App\Criticalmass\PlannedRoute;

use App\Criticalmass\Geo\PointReduction\PointCap;

/**
 * Dünnt einen Routenverlauf aus: Ein Punkt bleibt, wenn er mindestens die Toleranz vom
 * zuletzt behaltenen entfernt liegt. Gerechnet wird in Metern, und jeder Punkt behält
 * seine Höhe — `RadialDistance` rechnet in Grad und kennt nur Lage.
 *
 * Erster und letzter Punkt bleiben immer.
 */
final class RoutePointReducer
{
    /** Grundtoleranz: feiner als die Polylinie einer Aktivität, damit ein Gerät Abzweige trifft. */
    public const float TOLERANCE_METERS = 5.0;

    /** Gröber als so wird nicht ausgedünnt; was dann noch zu lang ist, kürzt PointCap gleichmäßig. */
    private const float MAX_TOLERANCE_METERS = 160.0;

    /**
     * @param list<RoutePoint> $points
     *
     * @return list<RoutePoint>
     */
    public static function reduce(array $points, float $toleranceMeters = self::TOLERANCE_METERS): array
    {
        $count = count($points);

        if ($count < 3 || $toleranceMeters <= 0.0) {
            return $points;
        }

        $kept = $points[0];
        $result = [$kept];

        for ($index = 1; $index < $count - 1; ++$index) {
            if (RouteGeometry::meters($kept, $points[$index]) >= $toleranceMeters) {
                $kept = $points[$index];
                $result[] = $kept;
            }
        }

        $result[] = $points[$count - 1];

        return $result;
    }

    /**
     * Dünnt mit wachsender Toleranz aus, bis höchstens $maxPoints Punkte bleiben.
     *
     * @param list<RoutePoint> $points
     *
     * @return list<RoutePoint>
     */
    public static function fit(array $points, int $maxPoints, float $toleranceMeters = self::TOLERANCE_METERS): array
    {
        $reduced = self::reduce($points, $toleranceMeters);

        while (count($reduced) > $maxPoints && $toleranceMeters < self::MAX_TOLERANCE_METERS) {
            $toleranceMeters *= 2;
            $reduced = self::reduce($reduced, $toleranceMeters);
        }

        return PointCap::cap($reduced, $maxPoints);
    }
}
