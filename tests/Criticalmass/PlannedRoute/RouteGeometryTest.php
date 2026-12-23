<?php declare(strict_types=1);

namespace Tests\Criticalmass\PlannedRoute;

use App\Criticalmass\PlannedRoute\RouteGeometry;
use App\Criticalmass\PlannedRoute\RoutePoint;
use PHPUnit\Framework\TestCase;

class RouteGeometryTest extends TestCase
{
    public function testTheDistanceIsMeasuredInKilometers(): void
    {
        // Ein Breitengrad sind rund 111,2 km.
        $distance = RouteGeometry::distanceKm([new RoutePoint(53.0, 10.0), new RoutePoint(53.5, 10.0), new RoutePoint(54.0, 10.0)]);

        $this->assertEqualsWithDelta(111.2, $distance, 0.1);
        $this->assertSame(0.0, RouteGeometry::distanceKm([]));
        $this->assertSame(0.0, RouteGeometry::distanceKm([new RoutePoint(53.0, 10.0)]));
    }

    public function testTheElevationGainIgnoresNoiseAndDescents(): void
    {
        $points = array_map(
            static fn (?float $elevation): RoutePoint => new RoutePoint(53.0, 10.0, $elevation),
            [100.0, 101.0, 100.5, 110.0, null, 104.0, 114.0, 113.0],
        );

        // 100 → 110 und 104 → 114; die Schritte unter drei Metern zählen nicht.
        $this->assertSame(20.0, RouteGeometry::elevationGain($points));
    }

    public function testWithoutElevationsThereIsNoGain(): void
    {
        $this->assertNull(RouteGeometry::elevationGain([new RoutePoint(53.0, 10.0), new RoutePoint(53.1, 10.0)]));
        $this->assertSame(0.0, RouteGeometry::elevationGain([new RoutePoint(53.0, 10.0, 12.0)]));
    }

    public function testPolylineAndElevationsSurviveTheRoundTrip(): void
    {
        $points = [new RoutePoint(53.25, 10.41, 20.0), new RoutePoint(53.25075, 10.41012, null), new RoutePoint(-33.86785, 151.20732, 3.5)];

        $polyline = RouteGeometry::encodePolyline($points);
        $elevations = RouteGeometry::elevations($points);

        $this->assertSame([20.0, null, 3.5], $elevations);
        // Aus der Datenbank kommt die Liste als JSON zurück, ganze Zahlen also als int.
        $decoded = RouteGeometry::decode($polyline, json_decode((string) json_encode($elevations), true));

        $this->assertCount(3, $decoded);
        $this->assertEqualsWithDelta(-33.86785, $decoded[2]->latitude, 0.000001);
        $this->assertEqualsWithDelta(151.20732, $decoded[2]->longitude, 0.000001);
        $this->assertSame(20.0, $decoded[0]->elevation);
        $this->assertNull($decoded[1]->elevation);
        $this->assertSame(3.5, $decoded[2]->elevation);
    }

    public function testARouteWithoutAnyElevationStoresNone(): void
    {
        $this->assertNull(RouteGeometry::elevations([new RoutePoint(53.0, 10.0), new RoutePoint(53.1, 10.0)]));
    }

    public function testElevationsThatDoNotFitThePolylineAreIgnored(): void
    {
        $polyline = RouteGeometry::encodePolyline([new RoutePoint(53.0, 10.0), new RoutePoint(53.1, 10.0)]);

        $decoded = RouteGeometry::decode($polyline, [1.0, 2.0, 3.0]);

        $this->assertCount(2, $decoded);
        $this->assertNull($decoded[0]->elevation);
        $this->assertSame([], RouteGeometry::decode(''));
    }

    public function testThePolylineReaderAgreesWithTheReferenceExample(): void
    {
        // Das Beispiel aus Googles Beschreibung des Formats.
        $this->assertSame(
            [[38.5, -120.2], [40.7, -120.95], [43.252, -126.453]],
            RouteGeometry::decodeCoordinates('_p~iF~ps|U_ulLnnqC_mqNvxq`@'),
        );
        $this->assertSame([], RouteGeometry::decodeCoordinates(''));

        // Ganze Grad bleiben Kommazahlen.
        $this->assertSame([[53.0, 10.0], [-1.0, 0.0]], RouteGeometry::decodeCoordinates(\Polyline::encode([[53.0, 10.0], [-1.0, 0.0]])));
    }

    public function testThePolylineReaderRefusesWhatIsNoPolyline(): void
    {
        $polyline = RouteGeometry::encodePolyline([new RoutePoint(53.25, 10.41), new RoutePoint(53.26, 10.42)]);

        foreach ([
            'abgeschnitten' => substr($polyline, 0, -1) . '_',
            'ungerade Zahl von Werten' => $polyline . '_ibE',
            'Leerzeichen' => $polyline . ' ',
            'Zeilenumbruch' => $polyline . "\n",
            'Umlaut' => $polyline . 'ä',
            'Tilde und Löschzeichen' => $polyline . "\x7F\x7F",
            'endlose Fortsetzung' => str_repeat('~', 40),
            'Breite jenseits des Pols' => \Polyline::encode([[53.25, 10.41], [90.5, 10.41]]),
            'Länge jenseits der Datumsgrenze' => \Polyline::encode([[53.25, 10.41], [53.25, -180.5]]),
        ] as $name => $broken) {
            $this->assertNull(RouteGeometry::decodeCoordinates($broken), $name);
            $this->assertSame([], RouteGeometry::decode($broken), $name);
        }
    }
}
