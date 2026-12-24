<?php declare(strict_types=1);

namespace App\Criticalmass\PlannedRoute\Routing;

use App\Criticalmass\PlannedRoute\RouteGeometry;
use App\Criticalmass\PlannedRoute\RoutePoint;

/**
 * Ein Abschnitt, den der Routing-Dienst rechnen soll: von einem Stützpunkt zum nächsten.
 */
final readonly class SegmentRequest
{
    /** Luftlinie, bis zu der ein Abschnitt gerechnet wird, in Metern. */
    public const float MAX_METERS = 50_000.0;

    /** Darunter liegen Anfang und Ende am selben Ort; da gibt es nichts zu rechnen. */
    public const float MIN_METERS = 1.0;

    public function __construct(
        public RoutePoint $from,
        public RoutePoint $to,
    ) {
    }

    /**
     * Ob ein Punkt ein Ort auf der Erde ist. 0/0 ist nie ein Ort, sondern ein fehlender Wert.
     */
    public static function isPlace(float $latitude, float $longitude): bool
    {
        return is_finite($latitude) && is_finite($longitude)
            && abs($latitude) <= 90.0 && abs($longitude) <= 180.0
            && !(abs($latitude) < 1e-6 && abs($longitude) < 1e-6);
    }

    /**
     * Ob der Abschnitt überhaupt an den Dienst gehen darf: zwei Orte, nicht derselbe und
     * nicht weiter auseinander als die Grenze. Der Dienst rechnet sonst auch quer durch Europa.
     */
    public function isRoutable(): bool
    {
        if (!self::isPlace($this->from->latitude, $this->from->longitude) || !self::isPlace($this->to->latitude, $this->to->longitude)) {
            return false;
        }

        $meters = RouteGeometry::meters($this->from, $this->to);

        return $meters >= self::MIN_METERS && $meters <= self::MAX_METERS;
    }
}
