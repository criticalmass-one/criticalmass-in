<?php declare(strict_types=1);

namespace App\Criticalmass\PlannedRoute\Routing;

use App\Criticalmass\PlannedRoute\RoutePoint;

/**
 * Der gerechnete Verlauf eines Abschnitts, vom Anfang bis zum Ende — oder die Auskunft,
 * dass der Dienst für diesen Abschnitt nicht geantwortet hat (`$failed`, ohne Punkte).
 * „Kein Weg“ ist keins von beiden: Dafür steht null in der Liste des Routers.
 */
final readonly class RoutedSegment
{
    /**
     * @param list<RoutePoint> $points
     */
    public function __construct(
        public array $points,
        public bool $failed = false,
    ) {
    }

    /**
     * Der Dienst ist für diesen Abschnitt ausgefallen; ein neuer Versuch kann gelingen.
     */
    public static function unanswered(): self
    {
        return new self([], true);
    }
}
