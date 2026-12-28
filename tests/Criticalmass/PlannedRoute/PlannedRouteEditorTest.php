<?php declare(strict_types=1);

namespace Tests\Criticalmass\PlannedRoute;

use App\Criticalmass\PlannedRoute\PlannedRouteEditException;
use App\Criticalmass\PlannedRoute\PlannedRouteEditor;
use App\Criticalmass\PlannedRoute\RouteGeometry;
use App\Criticalmass\PlannedRoute\RoutePoint;
use App\Criticalmass\PlannedRoute\RouteWaypointDeriver;
use App\Entity\PlannedRoute;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PlannedRouteEditorTest extends TestCase
{
    public function testTheServerComputesDistanceAndElevationGainItself(): void
    {
        $points = $this->line(5);
        $route = new PlannedRoute();
        $before = $route->getUpdatedAt();

        (new PlannedRouteEditor())->apply(
            $route,
            RouteGeometry::encodePolyline($points),
            $this->marks([0, 2, 4], PlannedRouteEditor::MODE_STRAIGHT),
            '[20, 30, 40.04, null, 60]',
        );

        $this->assertSame(RouteGeometry::encodePolyline($points), $route->getPolyline());
        $this->assertEqualsWithDelta(4 * 0.1112, $route->getDistance(), 0.001);
        $this->assertSame(40.0, $route->getElevationGain());
        $this->assertSame([20.0, 30.0, 40.0, null, 60.0], $route->getElevations());
        $this->assertGreaterThanOrEqual($before, $route->getUpdatedAt());
    }

    public function testWaypointsTakeTheirPlaceFromThePolyline(): void
    {
        $points = $this->line(4);
        $route = new PlannedRoute();

        // Was der Browser als Lage mitschickt, zählt nicht.
        (new PlannedRouteEditor())->apply(
            $route,
            RouteGeometry::encodePolyline($points),
            (string) json_encode([
                ['lat' => 1.0, 'lon' => 2.0, 'i' => 0, 'mode' => 'straight', 'x' => 'y'],
                ['lat' => 'nirgends', 'i' => 1, 'mode' => 'routed'],
                ['i' => 3, 'mode' => 'imported'],
            ]),
            '',
        );

        $this->assertSame([
            ['lat' => 53.25, 'lon' => 10.41, 'i' => 0, 'mode' => 'straight'],
            ['lat' => 53.251, 'lon' => 10.41, 'i' => 1, 'mode' => 'routed'],
            ['lat' => 53.253, 'lon' => 10.41, 'i' => 3, 'mode' => 'imported'],
        ], $route->getWaypoints());
        $this->assertNull($route->getElevations());
        $this->assertNull($route->getElevationGain());
    }

    public function testASegmentThatStillWaitsForItsProfileKeepsThatMark(): void
    {
        $editor = new PlannedRouteEditor();
        $route = new PlannedRoute();
        $polyline = RouteGeometry::encodePolyline($this->line(7));

        // Nach einem Profilwechsel behält ein Abschnitt seinen alten Verlauf und gilt als offen.
        $editor->apply($route, $polyline, (string) json_encode([
            ['i' => 0, 'mode' => 'routed', 'pending' => true],
            ['i' => 2, 'mode' => 'routed', 'pending' => true],
            ['i' => 3, 'mode' => 'routed'],
            ['i' => 4, 'mode' => 'routed', 'pending' => false],
            ['i' => 5, 'mode' => 'straight', 'pending' => true],
            ['i' => 6, 'mode' => 'routed', 'pending' => 'true'],
        ]), '', 'fastbike');

        $this->assertSame([
            // Am ersten Stützpunkt kommt kein Abschnitt an.
            ['lat' => 53.25, 'lon' => 10.41, 'i' => 0, 'mode' => 'routed'],
            ['lat' => 53.252, 'lon' => 10.41, 'i' => 2, 'mode' => 'routed', 'pending' => true],
            ['lat' => 53.253, 'lon' => 10.41, 'i' => 3, 'mode' => 'routed'],
            ['lat' => 53.254, 'lon' => 10.41, 'i' => 4, 'mode' => 'routed'],
            // Nur wer Wegen folgt, kann auf einen Weg warten; und nur ein echtes true zählt.
            ['lat' => 53.255, 'lon' => 10.41, 'i' => 5, 'mode' => 'straight'],
            ['lat' => 53.256, 'lon' => 10.41, 'i' => 6, 'mode' => 'routed'],
        ], $route->getWaypoints());
        $this->assertSame('fastbike', $route->getProfile());

        // Beim nächsten Öffnen steht die Marke wieder im Formular: Der Editor fragt den Abschnitt erneut.
        $marks = json_decode($editor->formData($route)['waypoints'], true);
        $this->assertTrue($marks[1]['pending']);
        $this->assertArrayNotHasKey('pending', $marks[2]);

        // Ist der Abschnitt gerechnet, schickt der Editor die Marke nicht mehr mit, und sie ist weg.
        $editor->apply($route, $polyline, $this->marks([0, 2, 3, 4, 5, 6], PlannedRouteEditor::MODE_ROUTED), '', 'fastbike');
        $this->assertSame([], array_filter((array) $route->getWaypoints(), static fn (array $mark): bool => array_key_exists('pending', $mark)));
    }

    public function testElevationsWithoutAnyValueCountAsNone(): void
    {
        $route = new PlannedRoute();

        (new PlannedRouteEditor())->apply($route, RouteGeometry::encodePolyline($this->line(2)), $this->marks([0, 1]), '[null, null]');
        $this->assertNull($route->getElevations());

        (new PlannedRouteEditor())->apply($route, RouteGeometry::encodePolyline($this->line(2)), $this->marks([0, 1]), 'null');
        $this->assertNull($route->getElevations());
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function rejected(): iterable
    {
        $line = RouteGeometry::encodePolyline(self::points(4));
        $marks = self::marksFor([0, 3]);
        $invalid = PlannedRouteEditor::MESSAGE_INVALID;
        $short = PlannedRouteEditor::MESSAGE_TOO_SHORT;

        yield 'keine Polylinie' => ['', $marks, '', $short];
        yield 'ein einzelner Punkt' => [RouteGeometry::encodePolyline(self::points(1)), self::marksFor([0]), '', $short];
        yield 'zweimal derselbe Punkt' => [\Polyline::encode([[53.25, 10.41], [53.25, 10.41]]), self::marksFor([0, 1]), '', $short];
        yield 'fremde Zeichen' => [$line . ' <', $marks, '', $invalid];
        yield 'Zeilenumbruch am Ende' => [$line . "\n", $marks, '', $invalid];
        yield 'ungerade Zahl von Werten' => [$line . '_ibE', $marks, '', $invalid];
        yield 'ein Punkt auf 0/0' => [\Polyline::encode([[53.25, 10.41], [0.0, 0.0], [53.26, 10.41]]), self::marksFor([0, 2]), '', $invalid];
        yield 'Breite außerhalb der Erde' => [\Polyline::encode([[53.25, 10.41], [91.0, 10.41]]), self::marksFor([0, 1]), '', $invalid];
        yield 'Länge außerhalb der Erde' => [\Polyline::encode([[53.25, 10.41], [53.25, 181.0]]), self::marksFor([0, 1]), '', $invalid];
        yield 'zu viele Punkte' => [RouteGeometry::encodePolyline(self::points(PlannedRoute::MAX_POINTS + 1)), self::marksFor([0, PlannedRoute::MAX_POINTS]), '', PlannedRouteEditor::MESSAGE_TOO_MANY_POINTS];
        yield 'überlange Polylinie' => [str_repeat('?', PlannedRouteEditor::MAX_POLYLINE_LENGTH + 1), $marks, '', PlannedRouteEditor::MESSAGE_TOO_MANY_POINTS];

        yield 'Stützpunkte: kein JSON' => [$line, 'kaputt', '', $invalid];
        yield 'Stützpunkte: leer' => [$line, '', '', $invalid];
        yield 'Stützpunkte: keine Liste' => [$line, '{"0": {"i": 0, "mode": "straight"}, "a": {"i": 3, "mode": "straight"}}', '', $invalid];
        yield 'Stützpunkte: nur einer' => [$line, self::marksFor([0]), '', $short];
        yield 'Stützpunkte: absteigend' => [$line, self::marksFor([0, 2, 1, 3]), '', $invalid];
        yield 'Stützpunkte: doppelter Index' => [$line, self::marksFor([0, 1, 1, 3]), '', $invalid];
        yield 'Stützpunkte: beginnen nicht am Anfang' => [$line, self::marksFor([1, 3]), '', $invalid];
        yield 'Stützpunkte: enden nicht am Ende' => [$line, self::marksFor([0, 2]), '', $invalid];
        yield 'Stützpunkte: Index hinter dem Ende' => [$line, self::marksFor([0, 4]), '', $invalid];
        yield 'Stützpunkte: Index als Text' => [$line, '[{"i": "0", "mode": "straight"}, {"i": 3, "mode": "straight"}]', '', $invalid];
        yield 'Stützpunkte: Index als Kommazahl' => [$line, '[{"i": 0, "mode": "straight"}, {"i": 3.0, "mode": "straight"}]', '', $invalid];
        yield 'Stützpunkte: unbekannte Art' => [$line, self::marksFor([0, 3], 'geflogen'), '', $invalid];
        yield 'Stützpunkte: Zahl statt Eintrag' => [$line, '[0, 3]', '', $invalid];
        yield 'Stützpunkte: zu tief verschachtelt' => [$line, '[{"i": 0, "mode": "straight"}, {"i": 3, "mode": {"a": "straight"}}]', '', $invalid];
        yield 'Stützpunkte: zu viele' => [
            RouteGeometry::encodePolyline(self::points(RouteWaypointDeriver::MAX_WAYPOINTS + 1)),
            self::marksFor(range(0, RouteWaypointDeriver::MAX_WAYPOINTS)),
            '',
            PlannedRouteEditor::MESSAGE_TOO_MANY_WAYPOINTS,
        ];

        yield 'Höhen: eine zu wenig' => [$line, $marks, '[1, 2, 3]', $invalid];
        yield 'Höhen: eine zu viel' => [$line, $marks, '[1, 2, 3, 4, 5]', $invalid];
        yield 'Höhen: Text' => [$line, $marks, '[1, 2, "drei", 4]', $invalid];
        yield 'Höhen: über dem Everest' => [$line, $marks, '[1, 2, 90000, 4]', $invalid];
        yield 'Höhen: keine Liste' => [$line, $marks, '{"a": 1, "b": 2, "c": 3, "d": 4}', $invalid];
        yield 'Höhen: verschachtelt' => [$line, $marks, '[1, 2, [3], 4]', $invalid];
        yield 'Höhen: kein JSON' => [$line, $marks, '1;2;3;4', $invalid];
    }

    #[DataProvider('rejected')]
    public function testUnusableInputIsRejectedAndLeavesTheRouteAlone(string $polyline, string $waypoints, string $elevations, string $message): void
    {
        $original = $this->line(3);
        $route = (new PlannedRoute())
            ->setTitle('Feierabendrunde')
            ->setPolyline(RouteGeometry::encodePolyline($original))
            ->setDistance(0.222)
            ->setWaypoints(null);
        $updatedAt = $route->getUpdatedAt();

        try {
            (new PlannedRouteEditor())->apply($route, $polyline, $waypoints, $elevations);
            $this->fail('Die Eingabe hätte abgelehnt werden müssen.');
        } catch (PlannedRouteEditException $exception) {
            $this->assertSame($message, $exception->getMessage());
        }

        $this->assertSame(RouteGeometry::encodePolyline($original), $route->getPolyline());
        $this->assertSame(0.222, $route->getDistance());
        $this->assertNull($route->getWaypoints());
        $this->assertSame($updatedAt, $route->getUpdatedAt());
    }

    public function testAnImportedRouteGetsItsWaypointsOnlyInTheForm(): void
    {
        $points = $this->line(61);
        $route = (new PlannedRoute())
            ->setTitle('Aus der Datei')
            ->setPolyline(RouteGeometry::encodePolyline($points))
            ->setElevations(RouteGeometry::elevations($points));

        $data = (new PlannedRouteEditor())->formData($route);

        $this->assertArrayNotHasKey('title', $data);
        $this->assertSame($route->getPolyline(), $data['polyline']);
        $this->assertSame([
            ['lat' => 53.25, 'lon' => 10.41, 'i' => 0, 'mode' => 'imported'],
            ['lat' => 53.31, 'lon' => 10.41, 'i' => 60, 'mode' => 'imported'],
        ], json_decode($data['waypoints'], true));
        $this->assertCount(61, json_decode($data['elevations'], true));
        $this->assertNull($route->getWaypoints(), 'Abgeleitet wird für das Formular, gespeichert erst beim Absenden.');

        // Was das Formular bekommt, nimmt der Editor unverändert wieder an.
        (new PlannedRouteEditor())->apply($route, $data['polyline'], $data['waypoints'], $data['elevations']);
        $this->assertCount(2, (array) $route->getWaypoints());
        $this->assertSame(60.0, $route->getElevationGain());
    }

    public function testSavedWaypointsAndAnEmptyRouteGoIntoTheFormAsTheyAre(): void
    {
        $editor = new PlannedRouteEditor();

        // Ohne Angabe fängt der Editor mit dem Standardprofil an.
        $this->assertSame(['polyline' => '', 'waypoints' => '[]', 'elevations' => '', 'profile' => 'trekking', 'preference' => 'balanced'], $editor->formData(new PlannedRoute()));

        $waypoints = [
            ['lat' => 53.25, 'lon' => 10.41, 'i' => 0, 'mode' => 'straight'],
            ['lat' => 53.252, 'lon' => 10.41, 'i' => 2, 'mode' => 'routed'],
        ];
        $route = (new PlannedRoute())->setPolyline(RouteGeometry::encodePolyline($this->line(3)))->setWaypoints($waypoints);

        $data = $editor->formData($route);

        $this->assertSame($waypoints, json_decode($data['waypoints'], true));
        $this->assertSame('', $data['elevations']);

        // Das gespeicherte Profil steht wieder in der Auswahl; eines, das es nicht mehr gibt, wird zum Standard.
        $this->assertSame('gravel', $editor->formData($route->setProfile('gravel'))['profile']);
        $this->assertSame('trekking', $editor->formData($route->setProfile('safety'))['profile']);

        // Für die Streckenführung gilt dasselbe.
        $this->assertSame('balanced', $editor->formData($route)['preference']);
        $this->assertSame('flat', $editor->formData($route->setPreference('flat'))['preference']);
        $this->assertSame('balanced', $editor->formData($route->setPreference('scenic'))['preference']);
    }

    public function testTheProfileIsOnlyKeptForRoutesThatFollowWays(): void
    {
        $editor = new PlannedRouteEditor();
        $polyline = RouteGeometry::encodePolyline($this->line(5));
        $route = new PlannedRoute();

        // Der erste Stützpunkt beschreibt keinen Abschnitt; hier folgt der zweite Abschnitt Wegen.
        $routed = (string) json_encode([['i' => 0, 'mode' => 'straight'], ['i' => 2, 'mode' => 'straight'], ['i' => 4, 'mode' => 'routed']]);
        $editor->apply($route, $polyline, $routed, '', 'fastbike-verylowtraffic');
        $this->assertSame('fastbike-verylowtraffic', $route->getProfile());

        // Wird die Route wieder ganz von Hand geführt, hat sie kein Profil mehr.
        $editor->apply($route, $polyline, $this->marks([0, 2, 4], PlannedRouteEditor::MODE_STRAIGHT), '', 'gravel');
        $this->assertNull($route->getProfile());

        $editor->apply($route, $polyline, (string) json_encode([['i' => 0, 'mode' => 'routed'], ['i' => 4, 'mode' => 'imported']]), '', 'gravel');
        $this->assertNull($route->getProfile());

        // Ohne Angabe bleibt die Spalte leer, auch mit Abschnitten entlang von Wegen.
        $editor->apply($route, $polyline, $routed, '', 'mtb');
        $editor->apply($route, $polyline, $routed, '');
        $this->assertNull($route->getProfile());
    }

    public function testThePreferenceIsOnlyKeptForRoutesThatFollowWays(): void
    {
        $editor = new PlannedRouteEditor();
        $polyline = RouteGeometry::encodePolyline($this->line(5));
        $route = new PlannedRoute();

        $routed = (string) json_encode([['i' => 0, 'mode' => 'straight'], ['i' => 2, 'mode' => 'straight'], ['i' => 4, 'mode' => 'routed']]);
        $editor->apply($route, $polyline, $routed, '', 'gravel', 'hilly');
        $this->assertSame('gravel', $route->getProfile());
        $this->assertSame('hilly', $route->getPreference());

        // Auch „ausgewogen“ steht in der Zeile: Es ist das, womit gerechnet wurde.
        $editor->apply($route, $polyline, $routed, '', 'gravel', 'balanced');
        $this->assertSame('balanced', $route->getPreference());

        // Wird die Route wieder ganz von Hand geführt, hat sie keine Streckenführung mehr.
        $editor->apply($route, $polyline, $this->marks([0, 2, 4], PlannedRouteEditor::MODE_STRAIGHT), '', 'gravel', 'flat');
        $this->assertNull($route->getPreference());

        $editor->apply($route, $polyline, (string) json_encode([['i' => 0, 'mode' => 'routed'], ['i' => 4, 'mode' => 'imported']]), '', 'gravel', 'flat');
        $this->assertNull($route->getPreference());

        // Ohne Angabe bleibt die Spalte leer, auch mit Abschnitten entlang von Wegen.
        $editor->apply($route, $polyline, $routed, '', 'mtb', 'shortest');
        $this->assertSame('shortest', $route->getPreference());
        $editor->apply($route, $polyline, $routed, '', 'mtb');
        $this->assertNull($route->getPreference());
        $editor->apply($route, $polyline, $routed, '', 'mtb', '');
        $this->assertNull($route->getPreference());
        $this->assertSame('mtb', $route->getProfile());
    }

    public function testAnUnknownPreferenceIsRejectedAndLeavesTheRouteAlone(): void
    {
        $editor = new PlannedRouteEditor();
        $polyline = RouteGeometry::encodePolyline($this->line(3));
        $route = (new PlannedRoute())->setProfile('trekking')->setPreference('flat');

        foreach (['scenic', 'FLAT', 'profile:uphillcost', 'trekking'] as $preference) {
            try {
                $editor->apply($route, $polyline, $this->marks([0, 2], PlannedRouteEditor::MODE_ROUTED), '', 'gravel', $preference);
                $this->fail('Diese Streckenführung gibt es nicht: ' . $preference);
            } catch (PlannedRouteEditException $exception) {
                $this->assertSame(PlannedRouteEditor::MESSAGE_INVALID, $exception->getMessage());
            }
        }

        $this->assertSame('trekking', $route->getProfile());
        $this->assertSame('flat', $route->getPreference());
        $this->assertSame('', $route->getPolyline());
    }

    public function testAnUnknownProfileIsRejectedAndLeavesTheRouteAlone(): void
    {
        $editor = new PlannedRouteEditor();
        $polyline = RouteGeometry::encodePolyline($this->line(3));
        $route = (new PlannedRoute())->setProfile('trekking')->setTitle('Bleibt');

        foreach (['car-vario', '../trekking', 'TREKKING'] as $profile) {
            try {
                $editor->apply($route, $polyline, $this->marks([0, 2], PlannedRouteEditor::MODE_ROUTED), '', $profile);
                $this->fail('Dieses Profil gibt es nicht: ' . $profile);
            } catch (PlannedRouteEditException $exception) {
                $this->assertSame(PlannedRouteEditor::MESSAGE_INVALID, $exception->getMessage());
            }
        }

        $this->assertSame('trekking', $route->getProfile());
        $this->assertSame('', $route->getPolyline());
    }

    /**
     * @param list<int> $indexes
     */
    private function marks(array $indexes, string $mode = PlannedRouteEditor::MODE_STRAIGHT): string
    {
        return self::marksFor($indexes, $mode);
    }

    /**
     * @param list<int> $indexes
     */
    private static function marksFor(array $indexes, string $mode = PlannedRouteEditor::MODE_STRAIGHT): string
    {
        return (string) json_encode(array_map(static fn (int $index): array => ['i' => $index, 'mode' => $mode], $indexes));
    }

    /**
     * @return list<RoutePoint>
     */
    private function line(int $count): array
    {
        return self::points($count);
    }

    /**
     * Nach Norden ab Lüneburg, je Punkt ein Tausendstel Grad (rund 111 m) und einen Meter höher.
     *
     * @return list<RoutePoint>
     */
    private static function points(int $count): array
    {
        $points = [];

        for ($i = 0; $i < $count; ++$i) {
            $points[] = new RoutePoint(round(53.25 + $i / 1000, 5), 10.41, 20.0 + $i);
        }

        return $points;
    }
}
