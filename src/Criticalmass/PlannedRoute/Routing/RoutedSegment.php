<?php declare(strict_types=1);

namespace App\Criticalmass\PlannedRoute\Routing;

use App\Criticalmass\PlannedRoute\RoutePoint;

/**
 * Der gerechnete Verlauf eines Abschnitts, vom Anfang bis zum Ende.
 */
final readonly class RoutedSegment
{
    /**
     * @param list<RoutePoint> $points
     */
    public function __construct(
        public array $points,
    ) {
    }
}
