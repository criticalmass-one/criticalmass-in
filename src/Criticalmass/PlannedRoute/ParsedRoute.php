<?php declare(strict_types=1);

namespace App\Criticalmass\PlannedRoute;

/**
 * Der Verlauf aus einer GPX-Datei, in Dateireihenfolge.
 */
final readonly class ParsedRoute
{
    /**
     * @param list<RoutePoint> $points
     */
    public function __construct(
        public ?string $name,
        public array $points,
    ) {
    }
}
