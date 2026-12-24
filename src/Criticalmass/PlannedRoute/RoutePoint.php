<?php declare(strict_types=1);

namespace App\Criticalmass\PlannedRoute;

/**
 * Ein Punkt eines Routenverlaufs: Lage und, wenn bekannt, Höhe in Metern. Eine Zeit gibt es nicht.
 */
final readonly class RoutePoint
{
    /**
     * Höhen außerhalb dieser Grenzen gibt es auf der Erde nicht: Messfehler, Platzhalter
     * oder Unsinn. Import, Editor und Routing-Dienst lesen die Grenzen hier.
     */
    public const float MIN_ELEVATION = -500.0;
    public const float MAX_ELEVATION = 9000.0;

    public function __construct(
        public float $latitude,
        public float $longitude,
        public ?float $elevation = null,
    ) {
    }

    public static function isElevation(float $meters): bool
    {
        return is_finite($meters) && $meters >= self::MIN_ELEVATION && $meters <= self::MAX_ELEVATION;
    }
}
