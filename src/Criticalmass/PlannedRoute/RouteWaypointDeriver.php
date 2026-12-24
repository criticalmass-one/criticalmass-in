<?php declare(strict_types=1);

namespace App\Criticalmass\PlannedRoute;

/**
 * Leitet aus einem importierten Verlauf die Stützpunkte für den Editor ab: die Punkte,
 * an denen die Linie am stärksten abknickt. Zwischen zwei Stützpunkten bleibt der
 * Verlauf, wie er ist.
 *
 * Ramer-Douglas-Peucker, aber nicht der aus `emcconville/point-reduction-algorithms`:
 * Der gibt Punkte ohne Index zurück, rechnet in Grad, kopiert bei jeder Teilung die Liste
 * und kennt keine Obergrenze. Hier wird immer der Abschnitt mit der größten Abweichung
 * geteilt, bis die Abweichung unter der Toleranz liegt oder die Höchstzahl erreicht ist —
 * ohne Rekursion, in Metern, und die Antwort sind Indizes in die Punktliste.
 *
 * Weil immer die größte Abweichung zuerst geteilt wird, wirkt die Höchstzahl wie eine
 * Toleranz, die so lange wächst, bis die Zahl passt: Übrig bleiben die stärksten Knicke.
 */
final class RouteWaypointDeriver
{
    /** So viele Stützpunkte hat eine Route höchstens. */
    public const int MAX_WAYPOINTS = 250;

    /**
     * So viele Stützpunkte werden höchstens abgeleitet. Bewusst weit unter der Höchstzahl:
     * Der Editor nimmt an der Grenze keinen Punkt mehr an, und eine importierte Route soll
     * sich verlängern und umlegen lassen, ohne dass vorher Stützpunkte fallen müssen.
     */
    public const int DERIVED_WAYPOINTS = 150;

    /** Weicht der Verlauf weniger ab, bekommt er keinen eigenen Stützpunkt. */
    public const float TOLERANCE_METERS = 30.0;

    private const float EARTH_RADIUS = 6_371_000.0;

    /**
     * @param list<RoutePoint> $points
     *
     * @return list<array{lat: float, lon: float, i: int, mode: string}>
     */
    public static function waypoints(array $points, int $maxWaypoints = self::DERIVED_WAYPOINTS, float $toleranceMeters = self::TOLERANCE_METERS): array
    {
        return array_map(static fn (int $index): array => [
            'lat' => $points[$index]->latitude,
            'lon' => $points[$index]->longitude,
            'i' => $index,
            'mode' => PlannedRouteEditor::MODE_IMPORTED,
        ], self::indexes($points, $maxWaypoints, $toleranceMeters));
    }

    /**
     * Aufsteigende Indizes; erster und letzter Punkt sind immer dabei.
     *
     * @param list<RoutePoint> $points
     *
     * @return list<int>
     */
    public static function indexes(array $points, int $maxWaypoints = self::DERIVED_WAYPOINTS, float $toleranceMeters = self::TOLERANCE_METERS): array
    {
        $count = count($points);

        if ($count < 3) {
            return array_keys($points);
        }

        [$x, $y] = self::project($points);
        $kept = [0 => true, $count - 1 => true];

        $queue = new \SplPriorityQueue();
        $queue->setExtractFlags(\SplPriorityQueue::EXTR_BOTH);
        self::enqueue($queue, $x, $y, 0, $count - 1);

        while (!$queue->isEmpty() && count($kept) < $maxWaypoints) {
            /** @var array{data: array{int, int, int}, priority: float} $entry */
            $entry = $queue->extract();

            if ($entry['priority'] < $toleranceMeters) {
                break;
            }

            [$start, $end, $split] = $entry['data'];
            $kept[$split] = true;

            self::enqueue($queue, $x, $y, $start, $split);
            self::enqueue($queue, $x, $y, $split, $end);
        }

        ksort($kept);

        return array_keys($kept);
    }

    /**
     * Merkt für das Stück zwischen zwei behaltenen Punkten den Punkt vor, der am weitesten
     * von ihrer Verbindung abliegt.
     *
     * @param \SplPriorityQueue<float, array{int, int, int}> $queue
     * @param list<float>                                    $x
     * @param list<float>                                    $y
     */
    private static function enqueue(\SplPriorityQueue $queue, array $x, array $y, int $start, int $end): void
    {
        if ($end - $start < 2) {
            return;
        }

        $ax = $x[$start];
        $ay = $y[$start];
        $dx = $x[$end] - $ax;
        $dy = $y[$end] - $ay;
        $length = $dx * $dx + $dy * $dy;

        $farthest = $start + 1;
        $maximum = -1.0;

        for ($index = $start + 1; $index < $end; ++$index) {
            $px = $x[$index] - $ax;
            $py = $y[$index] - $ay;

            // Bei einer Runde fallen Anfang und Ende zusammen: dann zählt der Abstand zum Punkt.
            $t = $length > 0.0 ? max(0.0, min(1.0, ($px * $dx + $py * $dy) / $length)) : 0.0;
            $distance = ($px - $t * $dx) ** 2 + ($py - $t * $dy) ** 2;

            if ($distance > $maximum) {
                $maximum = $distance;
                $farthest = $index;
            }
        }

        $queue->insert([$start, $end, $farthest], sqrt($maximum));
    }

    /**
     * Rechnet die Punkte in Meter um, flach um die mittlere Breite der Route. Für den
     * Vergleich von Abweichungen genügt das auch über mehrere hundert Kilometer.
     *
     * @param list<RoutePoint> $points
     *
     * @return array{list<float>, list<float>}
     */
    private static function project(array $points): array
    {
        $latitudes = array_map(static fn (RoutePoint $point): float => $point->latitude, $points);
        $shrink = cos(deg2rad((min($latitudes) + max($latitudes)) / 2));
        $x = [];
        $y = [];

        foreach ($points as $point) {
            $x[] = self::EARTH_RADIUS * deg2rad($point->longitude) * $shrink;
            $y[] = self::EARTH_RADIUS * deg2rad($point->latitude);
        }

        return [$x, $y];
    }
}
