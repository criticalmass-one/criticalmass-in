<?php declare(strict_types=1);

namespace App\Criticalmass\PlannedRoute;

/**
 * Ein Punkt eines Routenverlaufs: Lage und, wenn bekannt, Höhe in Metern. Eine Zeit gibt es nicht.
 */
final readonly class RoutePoint
{
    public function __construct(
        public float $latitude,
        public float $longitude,
        public ?float $elevation = null,
    ) {
    }
}
