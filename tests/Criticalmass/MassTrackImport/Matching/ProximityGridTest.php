<?php declare(strict_types=1);

namespace Tests\Criticalmass\MassTrackImport\Matching;

use App\Criticalmass\MassTrackImport\Matching\ProximityGrid;
use PHPUnit\Framework\TestCase;

final class ProximityGridTest extends TestCase
{
    /** Knapp 11 km nach Norden. */
    private const array ROUTE = [[53.50, 10.0], [53.54, 10.0], [53.58, 10.0], [53.60, 10.0]];

    public function testTheSameRouteManyTimesNeedsNoMorePoints(): void
    {
        $once = new ProximityGrid(150.0);
        $once->addRoute(self::ROUTE);

        $often = new ProximityGrid(150.0);

        for ($i = 0; $i < 50; ++$i) {
            $often->addRoute(self::ROUTE);
        }

        self::assertGreaterThan(100, $once->count());
        self::assertSame($once->count(), $often->count());
    }

    public function testNearAndFarPointsAreStillTold(): void
    {
        $grid = new ProximityGrid(150.0);
        $grid->addRoute(self::ROUTE);

        for ($latitude = 53.50; $latitude <= 53.60; $latitude += 0.0007) {
            // 100 m und 200 m neben der Strecke
            self::assertTrue($grid->isNear($latitude, 10.0015));
            self::assertFalse($grid->isNear($latitude, 10.0031));
        }
    }

    public function testASingleRouteIsLimited(): void
    {
        $route = [];

        for ($i = 0; $i < 2_000; ++$i) {
            $route[] = [50.0 + $i * 0.0005, 0 === $i % 2 ? 10.0 : 10.06];
        }

        $grid = new ProximityGrid(150.0);
        $grid->addRoute($route);

        self::assertLessThanOrEqual(ProximityGrid::MAX_POINTS_PER_ROUTE + 100, $grid->count());
        self::assertTrue($grid->isNear(50.0, 10.0));
    }
}
