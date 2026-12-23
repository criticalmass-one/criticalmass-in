<?php declare(strict_types=1);

namespace App\Criticalmass\PlannedRoute\Routing;

use App\Criticalmass\PlannedRoute\RoutePoint;

/**
 * Ein Abschnitt, den der Routing-Dienst rechnen soll: von einem Stützpunkt zum nächsten.
 */
final readonly class SegmentRequest
{
    public function __construct(
        public RoutePoint $from,
        public RoutePoint $to,
    ) {
    }
}
