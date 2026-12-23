<?php declare(strict_types=1);

namespace Tests\Criticalmass\PlannedRoute;

use App\Criticalmass\PlannedRoute\PlannedRouteEditor;
use App\Criticalmass\PlannedRoute\RoutePoint;
use App\Criticalmass\PlannedRoute\RouteWaypointDeriver;
use PHPUnit\Framework\TestCase;

class RouteWaypointDeriverTest extends TestCase
{
    /** Meter je Grad Breite */
    private const float DEGREE = 111_195.0;

    public function testAStraightLineKeepsOnlyItsEnds(): void
    {
        $points = $this->path([[0, 0], [0, 5000]], 50.0);

        $this->assertSame([0, count($points) - 1], RouteWaypointDeriver::indexes($points));
    }

    public function testCornersBecomeWaypointsWithTheirIndex(): void
    {
        // Ein Kilometer nach Norden, einer nach Osten, einer nach Süden.
        $points = $this->path([[0, 0], [0, 1000], [1000, 1000], [1000, 0]], 25.0);

        $this->assertSame([0, 40, 80, 120], RouteWaypointDeriver::indexes($points));

        $waypoints = RouteWaypointDeriver::waypoints($points);

        $this->assertCount(4, $waypoints);
        $this->assertSame(['lat', 'lon', 'i', 'mode'], array_keys($waypoints[1]));
        $this->assertSame(40, $waypoints[1]['i']);
        $this->assertSame($points[40]->latitude, $waypoints[1]['lat']);
        $this->assertSame($points[40]->longitude, $waypoints[1]['lon']);
        $this->assertSame([PlannedRouteEditor::MODE_IMPORTED], array_values(array_unique(array_column($waypoints, 'mode'))));
    }

    public function testTheToleranceIsMeasuredInMetersInBothDirections(): void
    {
        // Ein Schlenker von 20 m bleibt unter der Toleranz, einer von 40 m nicht —
        // nach Osten wie nach Norden. In Grad gerechnet wäre der Schlenker nach Osten
        // bei 53° Nord nur gut halb so groß.
        foreach ([[20.0, 2], [40.0, 3]] as [$bump, $expected]) {
            $this->assertCount($expected, RouteWaypointDeriver::indexes($this->path([[0, 0], [$bump, 500], [0, 1000]], 100.0)), 'nach Osten ' . $bump);
            $this->assertCount($expected, RouteWaypointDeriver::indexes($this->path([[0, 0], [500, $bump], [1000, 0]], 100.0)), 'nach Norden ' . $bump);
        }
    }

    public function testThereAreNeverMoreThanTheMaximum(): void
    {
        // Zickzack mit 200 m Ausschlag: jeder der 1.000 Punkte wäre ein Stützpunkt.
        $corners = [];

        for ($i = 0; $i <= 1000; ++$i) {
            $corners[] = [0 === $i % 2 ? 0.0 : 200.0, $i * 100.0];
        }

        $points = $this->path($corners, 1000.0);
        $indexes = RouteWaypointDeriver::indexes($points, RouteWaypointDeriver::MAX_WAYPOINTS);

        $this->assertCount(RouteWaypointDeriver::MAX_WAYPOINTS, $indexes);
        $this->assertSame(0, $indexes[0]);
        $this->assertSame(count($points) - 1, $indexes[count($indexes) - 1]);

        $sorted = $indexes;
        sort($sorted);
        $this->assertSame($sorted, $indexes);
        $this->assertSame($indexes, array_values(array_unique($indexes)));

        $this->assertCount(10, RouteWaypointDeriver::indexes($points, 10));
    }

    public function testDerivedWaypointsLeaveRoomBelowTheMaximum(): void
    {
        // Eine Stadtrunde von 40 km mit einem Knick alle 160 m: weit mehr Knicke, als
        // eine Route Stützpunkte haben darf. Abgeleitet wird trotzdem nur bis zum
        // Zielwert, damit der Editor an der importierten Route noch Punkte annimmt.
        $corners = [];

        for ($i = 0; $i <= 250; ++$i) {
            $corners[] = [0 === $i % 2 ? 0.0 : 120.0, $i * 160.0];
        }

        $points = $this->path($corners, 20.0);
        $waypoints = RouteWaypointDeriver::waypoints($points);

        $this->assertLessThan(RouteWaypointDeriver::MAX_WAYPOINTS, RouteWaypointDeriver::DERIVED_WAYPOINTS);
        $this->assertCount(RouteWaypointDeriver::DERIVED_WAYPOINTS, $waypoints);
        $this->assertCount(RouteWaypointDeriver::DERIVED_WAYPOINTS, RouteWaypointDeriver::indexes($points));
        $this->assertSame(0, $waypoints[0]['i']);
        $this->assertSame(count($points) - 1, $waypoints[count($waypoints) - 1]['i']);
    }

    public function testARoundTripKeepsItsFarEnd(): void
    {
        // Hin und auf demselben Weg zurück: Anfang und Ende fallen zusammen.
        $points = $this->path([[0, 0], [0, 2000], [0, 0]], 50.0);

        $this->assertSame([0, 40, 80], RouteWaypointDeriver::indexes($points));
    }

    public function testShortListsStayAsTheyAre(): void
    {
        $this->assertSame([], RouteWaypointDeriver::indexes([]));
        $this->assertSame([0], RouteWaypointDeriver::indexes([new RoutePoint(53.25, 10.41)]));
        $this->assertSame([0, 1], RouteWaypointDeriver::indexes([new RoutePoint(53.25, 10.41), new RoutePoint(53.25, 10.41)]));
    }

    public function testTwentyThousandPointsAreNoProblem(): void
    {
        $corners = [];

        for ($i = 0; $i <= 400; ++$i) {
            $corners[] = [sin($i / 7) * 800.0, $i * 250.0];
        }

        $points = $this->path($corners, 5.0);
        $this->assertGreaterThan(19_000, count($points));

        $start = microtime(true);
        $indexes = RouteWaypointDeriver::indexes($points);

        $this->assertLessThan(5.0, microtime(true) - $start);
        $this->assertLessThanOrEqual(RouteWaypointDeriver::DERIVED_WAYPOINTS, count($indexes));
        $this->assertGreaterThan(50, count($indexes));
    }

    /**
     * Ein Linienzug über die Ecken (Meter nach Osten, Meter nach Norden ab Lüneburg), mit
     * einem Punkt alle $step Meter.
     *
     * @param list<array{float|int, float|int}> $corners
     *
     * @return list<RoutePoint>
     */
    private function path(array $corners, float $step): array
    {
        $points = [];

        for ($corner = 1, $count = count($corners); $corner < $count; ++$corner) {
            [$fromEast, $fromNorth] = $corners[$corner - 1];
            [$toEast, $toNorth] = $corners[$corner];
            $steps = max(1, (int) round(hypot($toEast - $fromEast, $toNorth - $fromNorth) / $step));

            for ($i = 1 === $corner ? 0 : 1; $i <= $steps; ++$i) {
                $east = $fromEast + ($toEast - $fromEast) * $i / $steps;
                $north = $fromNorth + ($toNorth - $fromNorth) * $i / $steps;

                $points[] = new RoutePoint(
                    53.25 + $north / self::DEGREE,
                    10.41 + $east / (self::DEGREE * cos(deg2rad(53.25))),
                    20.0 + count($points),
                );
            }
        }

        return $points;
    }
}
