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

    public function testTheElevationProfileIsASeriesOverTheDistance(): void
    {
        // 101 Punkte nach Norden, je 0,001 Grad (rund 111 m) und einen Meter höher: 11,1 km, 100 m.
        $points = [];

        for ($i = 0; $i <= 100; ++$i) {
            $points[] = new RoutePoint(53.0 + $i / 1000, 10.0, 50.0 + $i);
        }

        $series = RouteGeometry::profileSeries($points, 10);

        $this->assertNotNull($series);
        $this->assertSame(['distance', 'elevation'], array_keys($series));
        $this->assertCount(10, $series['distance']);
        $this->assertCount(10, $series['elevation']);
        // Die Mitte des ersten und des letzten Zehntels der Strecke.
        $this->assertEqualsWithDelta(0.556, $series['distance'][0], 0.002);
        $this->assertEqualsWithDelta(10.564, $series['distance'][9], 0.01);
        $this->assertEqualsWithDelta(54.5, $series['elevation'][0], 0.6);
        $this->assertEqualsWithDelta(145.0, $series['elevation'][9], 0.6);

        // Nie mehr Stücke als Punkte.
        $this->assertCount(3, (array) (RouteGeometry::profileSeries(array_slice($points, 0, 3))['distance'] ?? null));
    }

    public function testStretchesWithoutElevationStayEmptyInTheProfile(): void
    {
        // Ein gerade gezeichneter Abschnitt zwischen zwei gerechneten: zwei Punkte ohne Höhe.
        $points = [
            new RoutePoint(53.000, 10.0, 10.0),
            new RoutePoint(53.001, 10.0, 12.0),
            new RoutePoint(53.002, 10.0),
            new RoutePoint(53.010, 10.0),
            new RoutePoint(53.011, 10.0, 30.0),
            new RoutePoint(53.012, 10.0, 31.0),
        ];

        $series = RouteGeometry::profileSeries($points, 4);

        $this->assertNotNull($series);
        $this->assertSame([11.0, null, null, 30.5], $series['elevation']);
    }

    public function testAShortGapIsFilledByDistance(): void
    {
        // Ein Tausendstel Grad Breite sind rund 111 m: 111 m und 333 m bis zu den Nachbarn.
        $points = [
            new RoutePoint(53.000, 10.0, 10.0),
            new RoutePoint(53.001, 10.0),
            new RoutePoint(53.004, 10.0, 30.0),
        ];

        $filled = RouteGeometry::fillElevationGaps($points);

        $this->assertSame([10.0, 15.0, 30.0], RouteGeometry::elevations($filled));
        // Die Lage bleibt, und die Eingabe auch.
        $this->assertSame(53.001, $filled[1]->latitude);
        $this->assertSame($points[0], $filled[0]);
        $this->assertNull($points[1]->elevation);
    }

    public function testAGapOfSeveralPointsIsFilledAsAWhole(): void
    {
        $filled = RouteGeometry::fillElevationGaps([
            new RoutePoint(53.000, 10.0, 10.0),
            new RoutePoint(53.001, 10.0),
            new RoutePoint(53.002, 10.0),
            new RoutePoint(53.003, 10.0),
            new RoutePoint(53.004, 10.0, 50.0),
        ]);

        $this->assertSame([10.0, 20.0, 30.0, 40.0, 50.0], RouteGeometry::elevations($filled));
    }

    public function testGapsAtTheEndsTakeTheNearestElevation(): void
    {
        $filled = RouteGeometry::fillElevationGaps([
            new RoutePoint(53.0000, 10.0),
            new RoutePoint(53.0005, 10.0, 12.0),
            new RoutePoint(53.0100, 10.0, 0.0),
            new RoutePoint(53.0105, 10.0),
        ]);

        // 0,0 m ist eine bekannte Höhe, keine Lücke.
        $this->assertSame([12.0, 12.0, 0.0, 0.0], RouteGeometry::elevations($filled));
    }

    public function testGapsLongerThanTheLimitStayEmpty(): void
    {
        $this->assertSame(500.0, RouteGeometry::MAX_ELEVATION_GAP_METERS);

        // Dazwischen: rund 445 m von Höhe zu Höhe werden gefüllt, rund 780 m nicht.
        $filled = RouteGeometry::fillElevationGaps([
            new RoutePoint(53.000, 10.0, 10.0),
            new RoutePoint(53.002, 10.0),
            new RoutePoint(53.004, 10.0, 30.0),
            new RoutePoint(53.007, 10.0),
            new RoutePoint(53.011, 10.0, 60.0),
        ]);
        $this->assertSame([10.0, 20.0, 30.0, null, 60.0], RouteGeometry::elevations($filled));

        // Die Folge zählt als Ganzes: Der einzelne Punkt liegt nah am Nachbarn, die Lücke ist trotzdem zu lang.
        $filled = RouteGeometry::fillElevationGaps([
            new RoutePoint(53.000, 10.0, 10.0),
            new RoutePoint(53.001, 10.0),
            new RoutePoint(53.006, 10.0),
            new RoutePoint(53.007, 10.0, 30.0),
        ]);
        $this->assertSame([10.0, null, null, 30.0], RouteGeometry::elevations($filled));

        // Am Rand: rund 445 m bis zur ersten Höhe werden gefüllt, rund 780 m bis zur letzten nicht.
        $filled = RouteGeometry::fillElevationGaps([
            new RoutePoint(53.000, 10.0),
            new RoutePoint(53.004, 10.0, 30.0),
            new RoutePoint(53.005, 10.0, 40.0),
            new RoutePoint(53.012, 10.0),
        ]);
        $this->assertSame([30.0, 30.0, 40.0, null], RouteGeometry::elevations($filled));

        // Die Grenze lässt sich mitgeben.
        $this->assertSame([10.0, null, 30.0], RouteGeometry::elevations(RouteGeometry::fillElevationGaps([
            new RoutePoint(53.000, 10.0, 10.0),
            new RoutePoint(53.001, 10.0),
            new RoutePoint(53.002, 10.0, 30.0),
        ], 100.0)));
    }

    public function testWithoutAnyElevationOrWithoutAGapNothingIsInvented(): void
    {
        $bare = [new RoutePoint(53.0, 10.0), new RoutePoint(53.001, 10.0), new RoutePoint(53.002, 10.0)];

        $this->assertSame($bare, RouteGeometry::fillElevationGaps($bare));
        $this->assertNull(RouteGeometry::elevations(RouteGeometry::fillElevationGaps($bare)));

        $complete = [new RoutePoint(53.0, 10.0, 1.0), new RoutePoint(53.001, 10.0, 2.0)];
        $this->assertSame($complete, RouteGeometry::fillElevationGaps($complete));
        $this->assertSame([], RouteGeometry::fillElevationGaps([]));
    }

    public function testAWaypointOnTopOfTheCourseTakesTheElevationBeforeIt(): void
    {
        // Abstand 0 zwischen den bekannten Nachbarn: keine Division durch 0.
        $filled = RouteGeometry::fillElevationGaps([
            new RoutePoint(53.0, 10.0, 10.0),
            new RoutePoint(53.0, 10.0),
            new RoutePoint(53.0, 10.0, 30.0),
        ]);

        $this->assertSame([10.0, 10.0, 30.0], RouteGeometry::elevations($filled));
    }

    public function testTheGainIsCountedFromTheStoredElevations(): void
    {
        $points = [
            new RoutePoint(53.000, 10.0, 100.0),
            new RoutePoint(53.001, 10.0, 102.0),
            new RoutePoint(53.002, 10.0),
            new RoutePoint(53.003, 10.0, 104.0),
        ];

        // Gespeichert: 100 → 104, ein Anstieg von 4 m über der Schwelle von 3 m.
        $this->assertSame(4.0, RouteGeometry::elevationGain($points));
        // Mit dem Zwischenwert 103 löste die Schwelle früher aus, und 104 fiele als Rauschen weg.
        // Deshalb bekommt der Anstieg die gefüllten Werte nie.
        $this->assertSame([100.0, 102.0, 103.0, 104.0], RouteGeometry::elevations(RouteGeometry::fillElevationGaps($points)));
        $this->assertSame(3.0, RouteGeometry::elevationGain(RouteGeometry::fillElevationGaps($points)));
    }

    public function testAWaypointWithoutElevationLeavesNoHoleInTheProfile(): void
    {
        // Fünf Punkte mit je rund 55 m Abstand, der mittlere ein Stützpunkt ohne Höhe.
        $points = [
            new RoutePoint(53.0000, 10.0, 10.0),
            new RoutePoint(53.0005, 10.0, 12.0),
            new RoutePoint(53.0010, 10.0),
            new RoutePoint(53.0015, 10.0, 16.0),
            new RoutePoint(53.0020, 10.0, 18.0),
        ];

        $series = RouteGeometry::profileSeries($points, 5);

        $this->assertNotNull($series);
        $this->assertSame([10.0, 12.0, 14.0, 16.0, 18.0], $series['elevation']);
    }

    public function testThereIsNoElevationProfileWithoutAtLeastTwoElevations(): void
    {
        $this->assertNull(RouteGeometry::profileSeries([]));
        $this->assertNull(RouteGeometry::profileSeries([new RoutePoint(53.0, 10.0), new RoutePoint(53.1, 10.0)]));
        $this->assertNull(RouteGeometry::profileSeries([new RoutePoint(53.0, 10.0, 5.0), new RoutePoint(53.1, 10.0)]));
        // Zwei Höhen am selben Ort sind keine Strecke.
        $this->assertNull(RouteGeometry::profileSeries([new RoutePoint(53.0, 10.0, 5.0), new RoutePoint(53.0, 10.0, 6.0)]));
    }

    public function testWithoutElevationsThereIsNoGain(): void
    {
        $this->assertNull(RouteGeometry::elevationGain([new RoutePoint(53.0, 10.0), new RoutePoint(53.1, 10.0)]));
        $this->assertSame(0.0, RouteGeometry::elevationGain([new RoutePoint(53.0, 10.0, 12.0)]));
    }

    public function testTheBoundsEncloseTheCourseRoundedOutwards(): void
    {
        $points = [
            new RoutePoint(53.25049, 10.41951),
            new RoutePoint(53.26051, 10.41051),
            new RoutePoint(53.25512, 10.42049),
        ];

        $this->assertSame([[53.25, 10.41], [53.261, 10.421]], RouteGeometry::bounds($points));
        // Ein Punkt genau auf der Stufe bleibt dort, auch südlich des Äquators und westlich von Greenwich.
        $this->assertSame([[-33.901, -70.65], [53.25, 10.41]], RouteGeometry::bounds([new RoutePoint(53.25, 10.41), new RoutePoint(-33.9001, -70.65)]));
        $this->assertSame([[53.25, 10.41], [53.25, 10.41]], RouteGeometry::bounds([new RoutePoint(53.25, 10.41)]));
        $this->assertNull(RouteGeometry::bounds([]));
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
