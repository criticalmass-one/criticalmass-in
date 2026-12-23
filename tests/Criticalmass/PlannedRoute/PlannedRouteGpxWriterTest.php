<?php declare(strict_types=1);

namespace Tests\Criticalmass\PlannedRoute;

use App\Criticalmass\Activity\GpxPointReader;
use App\Criticalmass\PlannedRoute\PlannedRouteGpxWriter;
use App\Criticalmass\PlannedRoute\RouteGeometry;
use App\Criticalmass\PlannedRoute\RoutePoint;
use App\Criticalmass\PlannedRoute\RoutePointReader;
use App\Entity\PlannedRoute;
use PHPUnit\Framework\TestCase;

class PlannedRouteGpxWriterTest extends TestCase
{
    public function testItWritesOneTrackWithoutTime(): void
    {
        $xml = (new PlannedRouteGpxWriter())->writePoints('Feierabendrunde', $this->line(30));

        $document = new \DOMDocument();
        $this->assertTrue($document->loadXML($xml));
        $gpx = $document->documentElement;

        $this->assertSame('gpx', $gpx->localName);
        $this->assertSame('http://www.topografix.com/GPX/1/1', $gpx->namespaceURI);
        $this->assertSame('1.1', $gpx->getAttribute('version'));
        $this->assertSame('criticalmass.in', $gpx->getAttribute('creator'));
        $this->assertCount(1, $document->getElementsByTagName('trk'));
        $this->assertCount(1, $document->getElementsByTagName('trkseg'));
        $this->assertCount(30, $document->getElementsByTagName('trkpt'));
        $this->assertCount(30, $document->getElementsByTagName('ele'));
        $this->assertCount(0, $document->getElementsByTagName('time'));
        $this->assertCount(0, $document->getElementsByTagName('rte'));
        $this->assertCount(0, $document->getElementsByTagName('wpt'));
        $this->assertSame('Feierabendrunde', $document->getElementsByTagName('trk')->item(0)->getElementsByTagName('name')->item(0)->textContent);
    }

    public function testElevationIsOnlyWrittenWhereItIsKnown(): void
    {
        $xml = (new PlannedRouteGpxWriter())->writePoints('Route', [
            new RoutePoint(53.25, 10.41, 20.0),
            new RoutePoint(53.26, 10.41),
            new RoutePoint(53.27, 10.41, 0.0),
        ]);

        $document = new \DOMDocument();
        $document->loadXML($xml);
        $points = $document->getElementsByTagName('trkpt');

        $this->assertSame('20.0', trim($points->item(0)->textContent));
        $this->assertSame(0, $points->item(1)->childNodes->length);
        $this->assertSame('0.0', trim($points->item(2)->textContent));
    }

    public function testCoordinatesAreWrittenAsPlainDecimals(): void
    {
        // PHP gibt 0.00005 als „5.0E-5“ aus; in GPX ist das keine gültige Zahl.
        $xml = (new PlannedRouteGpxWriter())->writePoints('Greenwich', [new RoutePoint(51.47793, 0.00005), new RoutePoint(51.478, -0.00002)]);

        $this->assertStringContainsString('lat="51.477930" lon="0.000050"', $xml);
        $this->assertStringContainsString('lon="-0.000020"', $xml);
        $this->assertStringNotContainsStringIgnoringCase('E-', $xml);
    }

    public function testTheExportHasAtMostTenThousandPoints(): void
    {
        $xml = (new PlannedRouteGpxWriter())->writePoints('Lang', $this->line(15_000));

        $this->assertLessThanOrEqual(10_000, substr_count($xml, '<trkpt '));
        $this->assertGreaterThan(5_000, substr_count($xml, '<trkpt '));
        $this->assertStringContainsString('lat="53.250000"', $xml);
        $this->assertStringContainsString(sprintf('lat="%.6F"', 53.25 + 14_999 * 0.0001), $xml);
    }

    public function testTheNameIsEscapedAndCleaned(): void
    {
        $xml = (new PlannedRouteGpxWriter())->writePoints("A & B <Tour>\x08", $this->line(3));

        $document = new \DOMDocument();
        $this->assertTrue($document->loadXML($xml));
        $this->assertSame('A & B <Tour>', $document->getElementsByTagName('name')->item(0)->textContent);

        $document->loadXML((new PlannedRouteGpxWriter())->writePoints("\x01", $this->line(3)));
        $this->assertSame('Route', $document->getElementsByTagName('name')->item(0)->textContent);
    }

    public function testTheExportOfARouteCanBeReadAgain(): void
    {
        $points = $this->line(200);
        $route = (new PlannedRoute())
            ->setTitle('Hin und zurück')
            ->setPolyline(RouteGeometry::encodePolyline($points))
            ->setElevations(RouteGeometry::elevations($points));

        $parsed = (new RoutePointReader())->read((new GpxPointReader())->parse((new PlannedRouteGpxWriter())->write($route)));

        $this->assertSame('Hin und zurück', $parsed->name);
        $this->assertCount(200, $parsed->points);
        $this->assertEqualsWithDelta(RouteGeometry::distanceKm($points), RouteGeometry::distanceKm($parsed->points), 0.001);
        $this->assertSame(20.0, $parsed->points[0]->elevation);
        $this->assertSame(219.0, $parsed->points[199]->elevation);
    }

    /**
     * Je Punkt rund 11 m nach Norden und einen Meter höher.
     *
     * @return list<RoutePoint>
     */
    private function line(int $count): array
    {
        $points = [];

        for ($i = 0; $i < $count; ++$i) {
            $points[] = new RoutePoint(53.25 + $i * 0.0001, 10.41, 20.0 + $i);
        }

        return $points;
    }
}
