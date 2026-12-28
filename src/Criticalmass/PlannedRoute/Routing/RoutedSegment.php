<?php declare(strict_types=1);

namespace App\Criticalmass\PlannedRoute\Routing;

use App\Criticalmass\PlannedRoute\RoutePoint;

/**
 * Der gerechnete Verlauf eines Abschnitts, vom Anfang bis zum Ende — oder die Auskunft,
 * dass der Dienst für diesen Abschnitt nicht geantwortet hat (`$failed`, ohne Punkte),
 * dazu `$timedOut`, wenn er die Rechnung nach seiner eigenen Frist abgebrochen hat.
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
        public bool $timedOut = false,
    ) {
    }

    /**
     * Der Dienst ist für diesen Abschnitt ausgefallen; ein neuer Versuch kann gelingen.
     */
    public static function unanswered(): self
    {
        return new self([], true);
    }

    /**
     * Der Dienst hat die Rechnung nach seiner eigenen Frist abgebrochen. Ein neuer Versuch
     * dauert wieder so lange; gefragt wird deshalb nur auf Wunsch, nie von selbst.
     */
    public static function timedOut(): self
    {
        return new self([], true, true);
    }
}
