<?php declare(strict_types=1);

namespace Tests\Criticalmass\PlannedRoute;

use App\Criticalmass\Activity\GpxPointReader;
use App\Criticalmass\PlannedRoute\ParsedRoute;
use App\Criticalmass\PlannedRoute\RoutePointReader;
use PHPUnit\Framework\TestCase;

class RoutePointReaderTest extends TestCase
{
    public function testATrackWithTimeIsRead(): void
    {
        $route = $this->read(RouteTestFiles::track(61, time: true));

        $this->assertCount(61, $route->points);
        $this->assertSame('Aus der Datei', $route->name);
        $this->assertEqualsWithDelta(53.25, $route->points[0]->latitude, 0.000001);
        $this->assertEqualsWithDelta(10.41, $route->points[0]->longitude, 0.000001);
        $this->assertSame(20.0, $route->points[0]->elevation);
        $this->assertSame(80.0, $route->points[60]->elevation);
    }

    public function testATrackWithoutTimeIsRead(): void
    {
        $route = $this->read(RouteTestFiles::track(61, time: false));

        $this->assertCount(61, $route->points);
    }

    public function testATrackWithoutElevationHasNone(): void
    {
        $route = $this->read(RouteTestFiles::track(10, elevation: false));

        $this->assertCount(10, $route->points);
        $this->assertNull($route->points[3]->elevation);
    }

    public function testARouteWithoutTrackIsRead(): void
    {
        $route = $this->read(RouteTestFiles::route(40, 'Feierabendrunde'));

        $this->assertCount(40, $route->points);
        $this->assertSame('Feierabendrunde', $route->name);
        $this->assertSame(59.0, $route->points[39]->elevation);
    }

    public function testTheTrackGoesBeforeAShortRoute(): void
    {
        $route = $this->read(RouteTestFiles::routeAndTrack(5, 61));

        $this->assertCount(61, $route->points);
        $this->assertSame('Voller Verlauf', $route->name);
    }

    public function testTheTrackWithTheMostPointsWins(): void
    {
        $route = $this->read(RouteTestFiles::wrap(
            '<trk><name>Kurz</name><trkseg>' . RouteTestFiles::points('trkpt', 3, false, false) . '</trkseg></trk>'
            . '<trk><name>Lang</name><trkseg>' . RouteTestFiles::points('trkpt', 9, false, false) . '</trkseg></trk>',
        ));

        $this->assertCount(9, $route->points);
        $this->assertSame('Lang', $route->name);
    }

    public function testSegmentsFollowEachOtherInFileOrder(): void
    {
        // Das zweite Segment liegt südlich des ersten: Nach Zeit oder Lage sortiert stünde es vorn.
        $route = $this->read(RouteTestFiles::wrap(
            '<trk><trkseg>' . RouteTestFiles::points('trkpt', 3, false, false, 53.30) . '</trkseg>'
            . '<trkseg>' . RouteTestFiles::points('trkpt', 2, false, false, 53.20) . '</trkseg></trk>',
        ));

        $this->assertCount(5, $route->points);
        $this->assertEqualsWithDelta(53.30, $route->points[0]->latitude, 0.000001);
        $this->assertEqualsWithDelta(53.20, $route->points[3]->latitude, 0.000001);
        $this->assertNull($route->name);
    }

    public function testPointsOnNullIslandAndOutsideTheGlobeAreDropped(): void
    {
        $route = $this->read(RouteTestFiles::wrap(
            '<trk><trkseg>'
            . '<trkpt lat="53.25" lon="10.41"/>'
            . '<trkpt lat="0" lon="0"/>'
            . '<trkpt lat="0.0" lon="0.000"/>'
            . '<trkpt lat="91" lon="10.41"/>'
            . '<trkpt lat="53.26" lon="181"/>'
            . '<trkpt lon="10.41"/>'
            . '<trkpt lat="53.26" lon="10.42"><ele>99999</ele></trkpt>'
            . '</trkseg></trk>',
        ));

        $this->assertCount(2, $route->points);
        $this->assertEqualsWithDelta(53.26, $route->points[1]->latitude, 0.000001);
        $this->assertNull($route->points[1]->elevation, 'Unglaubwürdige Höhe');
    }

    public function testThePointOnTheEquatorAtGreenwichMeridianStays(): void
    {
        $route = $this->read(RouteTestFiles::wrap('<trk><trkseg><trkpt lat="0" lon="10.41"/><trkpt lat="51.48" lon="0"/></trkseg></trk>'));

        $this->assertCount(2, $route->points);
    }

    public function testTheNameFallsBackToTheMetadata(): void
    {
        $route = $this->read(RouteTestFiles::wrap(
            '<metadata><name>  Sonntagsrunde  </name></metadata><trk><trkseg>' . RouteTestFiles::points('trkpt', 3, false, false) . '</trkseg></trk>',
        ));

        $this->assertSame('Sonntagsrunde', $route->name);
    }

    public function testAFileWithoutPointsIsEmpty(): void
    {
        $this->assertSame([], $this->read(RouteTestFiles::wrap('<wpt lat="53.25" lon="10.41"/>'))->points);
        $this->assertSame([], $this->read('kein xml')->points);
    }

    private function read(string $gpx): ParsedRoute
    {
        return (new RoutePointReader())->read((new GpxPointReader())->parse($gpx));
    }
}
