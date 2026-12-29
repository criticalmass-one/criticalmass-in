<?php declare(strict_types=1);

namespace Tests\Criticalmass\PlannedRoute;

use App\Criticalmass\PlannedRoute\RouteGeometry;
use App\Criticalmass\PlannedRoute\RoutePoint;
use App\Criticalmass\PlannedRoute\RoutePointReducer;
use PHPUnit\Framework\TestCase;

class RoutePointReducerTest extends TestCase
{
    public function testTheToleranceIsMeasuredInMeters(): void
    {
        // Ein Punkt je Meter nach Norden: Bei 4,5 m Toleranz bleibt jeder fünfte.
        $points = $this->line(101, 1.0);

        $reduced = RoutePointReducer::reduce($points, 4.5);

        $this->assertCount(21, $reduced);
        $this->assertEqualsWithDelta(5.0, RouteGeometry::meters($reduced[0], $reduced[1]), 0.1);
    }

    public function testTheToleranceIsTheSameInEastWestDirection(): void
    {
        // In Grad gerechnet bliebe bei 53° Nord nach Osten nur gut die Hälfte der Punkte.
        $points = [];

        for ($i = 0; $i <= 100; ++$i) {
            $points[] = new RoutePoint(53.25, 10.41 + $i / (111_195.0 * cos(deg2rad(53.25))));
        }

        $this->assertCount(21, RoutePointReducer::reduce($points, 4.5));
    }

    public function testFirstAndLastPointStay(): void
    {
        $points = $this->line(8, 1.0);

        $reduced = RoutePointReducer::reduce($points, 50.0);

        $this->assertSame([$points[0], $points[7]], $reduced);
    }

    public function testEveryKeptPointKeepsItsElevation(): void
    {
        $points = $this->line(101, 1.0);

        foreach (RoutePointReducer::reduce($points, 4.5) as $point) {
            $this->assertContains($point, $points);
            $this->assertNotNull($point->elevation);
        }

        $this->assertSame(100.0, RoutePointReducer::reduce($points, 4.5)[20]->elevation);
    }

    public function testShortListsStayAsTheyAre(): void
    {
        $points = $this->line(2, 0.1);

        $this->assertSame($points, RoutePointReducer::reduce($points, 4.5));
        $this->assertSame([], RoutePointReducer::reduce([], 5.0));
    }

    public function testFitCoarsensUntilTheLimitHolds(): void
    {
        // 30 km mit einem Punkt je 6 m: Bei 5 m Toleranz fällt keiner weg.
        $points = $this->line(5001, 6.0);

        $fitted = RoutePointReducer::fit($points, 1000);

        $this->assertLessThanOrEqual(1000, count($fitted));
        $this->assertGreaterThan(500, count($fitted));
        $this->assertSame($points[0], $fitted[0]);
        $this->assertSame($points[5000], $fitted[count($fitted) - 1]);
        $this->assertEqualsWithDelta(RouteGeometry::distanceKm($points), RouteGeometry::distanceKm($fitted), 0.001);
    }

    public function testFitNeverReturnsMoreThanTheLimit(): void
    {
        // Ein Punkt je Kilometer: Keine Toleranz dünnt das aus, es bleibt nur gleichmäßiges Kürzen.
        $fitted = RoutePointReducer::fit($this->line(500, 1000.0), 100);

        $this->assertCount(100, $fitted);
    }

    public function testFitLeavesAFittingRouteAlone(): void
    {
        $points = $this->line(50, 20.0);

        $this->assertSame($points, RoutePointReducer::fit($points, 1000));
    }

    /**
     * @return list<RoutePoint>
     */
    private function line(int $count, float $stepMeters): array
    {
        $points = [];

        for ($i = 0; $i < $count; ++$i) {
            $points[] = new RoutePoint(53.25 + $i * $stepMeters / 111_195.0, 10.41, (float) $i);
        }

        return $points;
    }
}
