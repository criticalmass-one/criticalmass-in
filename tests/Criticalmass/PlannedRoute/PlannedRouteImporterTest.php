<?php declare(strict_types=1);

namespace Tests\Criticalmass\PlannedRoute;

use App\Criticalmass\Activity\GpxPointReader;
use App\Criticalmass\Geo\FitService\FitToGpxConverter;
use App\Criticalmass\Geo\TcxService\TcxToGpxConverter;
use App\Criticalmass\Geo\TrackFile\TrackFileNormalizer;
use App\Criticalmass\PlannedRoute\PlannedRouteImporter;
use App\Criticalmass\PlannedRoute\PlannedRouteImportException;
use App\Criticalmass\PlannedRoute\RouteGeometry;
use App\Criticalmass\PlannedRoute\RoutePointReader;
use App\Entity\PlannedRoute;
use App\Entity\User;
use PHPUnit\Framework\TestCase;

class PlannedRouteImporterTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }

        $this->files = [];
    }

    public function testATrackBecomesARouteWithLengthAndElevation(): void
    {
        $user = new User();
        $route = $this->import(RouteTestFiles::track(61, time: true), 'runde.gpx', user: $user);

        $this->assertSame($user, $route->getUser());
        $this->assertSame(PlannedRoute::SOURCE_IMPORT, $route->getSource());
        $this->assertSame('Aus der Datei', $route->getTitle());
        // 60 Schritte von 0,00075° Breite sind gut 5 km und 60 m Anstieg.
        $this->assertEqualsWithDelta(5.0, $route->getDistance(), 0.01);
        $this->assertSame(60.0, $route->getElevationGain());
        $this->assertNull($route->getWaypoints());
        $this->assertNull($route->getProfile());

        $points = RouteGeometry::decode($route->getPolyline(), $route->getElevations());
        $this->assertCount(61, $points);
        $this->assertSame(20.0, $points[0]->elevation);
        $this->assertSame(80.0, $points[60]->elevation);
    }

    public function testATrackWithoutTimeAndARouteAreAccepted(): void
    {
        $this->assertEqualsWithDelta(5.0, $this->import(RouteTestFiles::track(61, time: false), 'planer.gpx')->getDistance(), 0.01);
        $this->assertEqualsWithDelta(5.0, $this->import(RouteTestFiles::route(61), 'navi.gpx')->getDistance(), 0.01);
    }

    public function testARouteWithoutElevationsStoresNone(): void
    {
        $route = $this->import(RouteTestFiles::track(20, elevation: false), 'flach.gpx');

        $this->assertNull($route->getElevations());
        $this->assertNull($route->getElevationGain());
    }

    public function testTheTitleComesFromTheFormThenTheFileThenTheFilename(): void
    {
        $this->assertSame('Mein Titel', $this->import(RouteTestFiles::track(), 'runde.gpx', '  Mein Titel ')->getTitle());
        $this->assertSame('Aus der Datei', $this->import(RouteTestFiles::track(), 'runde.gpx', '   ')->getTitle());
        $this->assertSame('Feierabend Runde', $this->import(RouteTestFiles::track(name: null), 'C:\\Touren\\Feierabend Runde.GPX')->getTitle());
        $this->assertSame('Route', $this->import(RouteTestFiles::track(name: null), '.gpx')->getTitle());
        $this->assertSame(255, mb_strlen($this->import(RouteTestFiles::track(name: str_repeat('ä', 400)), 'runde.gpx')->getTitle()));
        $this->assertSame('Zwei Zeilen', $this->import(RouteTestFiles::track(name: null), 'runde.gpx', "Zwei\x00\nZeilen")->getTitle());
    }

    public function testAPackedFileIsRead(): void
    {
        $route = $this->import((string) gzencode(RouteTestFiles::track(name: null)), 'runde.gpx.gz');

        $this->assertSame('runde', $route->getTitle());
        $this->assertEqualsWithDelta(5.0, $route->getDistance(), 0.01);
    }

    public function testADenseRecordingIsThinnedInMeters(): void
    {
        // Ein Punkt je 1,1 m: Bei fünf Metern Toleranz bleibt jeder fünfte.
        $xml = '<trk><trkseg>';

        for ($i = 0; $i < 1000; ++$i) {
            $xml .= sprintf('<trkpt lat="%.6F" lon="10.41"><ele>%d</ele></trkpt>', 53.25 + $i * 0.00001, $i);
        }

        $route = $this->import(RouteTestFiles::wrap($xml . '</trkseg></trk>'), 'dicht.gpx');
        $points = RouteGeometry::decode($route->getPolyline(), $route->getElevations());

        $this->assertLessThan(260, count($points));
        $this->assertGreaterThan(150, count($points));
        $this->assertCount(count($points), (array) $route->getElevations());
        $this->assertSame(999.0, $points[count($points) - 1]->elevation);
        $this->assertEqualsWithDelta(1.111, $route->getDistance(), 0.005);
    }

    public function testOnlyGpxIsAccepted(): void
    {
        // Der Inhalt ist GPX: Abgelehnt wird am Namen, bevor der Normalizer umwandeln würde.
        foreach (['kurs.fit', 'kurs.tcx', 'kurs.FIT.gz', 'kurs.tcx.gz'] as $name) {
            $this->assertRejected(PlannedRouteImporter::MESSAGE_NOT_GPX, RouteTestFiles::track(), $name);
        }
    }

    public function testFilesWithoutARouteAreRejected(): void
    {
        $this->assertRejected(PlannedRouteImporter::MESSAGE_UNREADABLE, 'kein xml', 'kaputt.gpx');
        $this->assertRejected(PlannedRouteImporter::MESSAGE_UNREADABLE, '<?xml version="1.0"', 'abgeschnitten.gpx');
        $this->assertRejected(PlannedRouteImporter::MESSAGE_EMPTY, RouteTestFiles::wrap('<wpt lat="53.25" lon="10.41"/>'), 'wegpunkte.gpx');
        $this->assertRejected(PlannedRouteImporter::MESSAGE_EMPTY, RouteTestFiles::track(1), 'punkt.gpx');
        $this->assertRejected(PlannedRouteImporter::MESSAGE_EMPTY, RouteTestFiles::wrap('<trk><trkseg><trkpt lat="53.25" lon="10.41"/><trkpt lat="53.25" lon="10.41"/></trkseg></trk>'), 'stehend.gpx');
    }

    public function testADtdIsRejectedByTheNormalizer(): void
    {
        $xml = str_replace('<gpx ', '<!DOCTYPE gpx [<!ENTITY a "b">]><gpx ', RouteTestFiles::track());

        try {
            $this->import($xml, 'dtd.gpx');
            $this->fail('Eine Datei mit DTD darf nicht angenommen werden.');
        } catch (PlannedRouteImportException $exception) {
            $this->assertStringContainsString('DTD', $exception->getMessage());
        }
    }

    public function testEncodingsThatHideADtdAreRejected(): void
    {
        $withDtd = self::withDtd(RouteTestFiles::track());
        $utf16 = str_replace('encoding="UTF-8"', 'encoding="UTF-16"', $withDtd);

        $this->assertRejectedForItsEncoding("\xFF\xFE" . mb_convert_encoding($utf16, 'UTF-16LE', 'UTF-8'), 'utf16le.gpx');
        $this->assertRejectedForItsEncoding("\xFE\xFF" . mb_convert_encoding($utf16, 'UTF-16BE', 'UTF-8'), 'utf16be.gpx');
        $this->assertRejectedForItsEncoding(mb_convert_encoding($utf16, 'UTF-16BE', 'UTF-8'), 'utf16-ohne-bom.gpx');
        $this->assertRejectedForItsEncoding(str_replace('encoding="UTF-8"', "encoding='utf-7'", RouteTestFiles::track()), 'utf7.gpx');
        $this->assertRejectedForItsEncoding((string) gzencode(mb_convert_encoding($utf16, 'UTF-16LE', 'UTF-8')), 'utf16.gpx.gz');

        $latin1 = mb_convert_encoding(str_replace('encoding="UTF-8"', 'encoding="ISO-8859-1"', RouteTestFiles::track(name: 'Lüneburg')), 'ISO-8859-1', 'UTF-8');
        $this->assertSame('Lüneburg', $this->import($latin1, 'latin1.gpx')->getTitle());
    }

    public function testAnEncodingDeclaredFarBehindTheStartIsStillSeen(): void
    {
        // libxml liest die Deklaration ganz, wie lang sie auch ist; die DTD steht in UTF-7 als „+ADwAIQ-DOCTYPE“ da.
        $utf7 = str_replace(
            ['<!', ' encoding="UTF-8"'],
            ['+ADwAIQ-', str_repeat(' ', 600) . 'encoding="UTF-7"'],
            self::withDtd(RouteTestFiles::track(name: null)),
        );

        $this->assertStringNotContainsString('<!DOCTYPE', $utf7);
        $this->assertRejectedForItsEncoding($utf7, 'utf7-gepolstert.gpx');
        $this->assertRejectedForItsEncoding((string) gzencode($utf7), 'utf7-gepolstert.gpx.gz');
    }

    public function testADeclarationThatIsNotPlainIsRejected(): void
    {
        $track = RouteTestFiles::track();

        foreach ([
            'zweimal' => ' encoding="UTF-8" encoding="UTF-7"',
            'ohne-anfuehrung' => ' encoding=UTF-7',
            'versteckt' => ' x="encoding" encoding="UTF-8"',
            'unbekannt' => ' encoding="IBM037"',
            'leer' => ' encoding=""',
        ] as $name => $declaration) {
            $this->assertRejectedForItsEncoding(str_replace(' encoding="UTF-8"', $declaration, $track), $name . '.gpx');
        }

        $this->assertRejectedForItsEncoding(str_replace('?>', '', $track), 'ohne-ende.gpx');

        // Ohne Angabe gilt UTF-8, und Leerraum oder ein UTF-8-BOM davor stören nicht.
        $this->assertEqualsWithDelta(5.0, $this->import(str_replace(' encoding="UTF-8"', '', $track), 'ohne-angabe.gpx')->getDistance(), 0.01);
        $this->assertEqualsWithDelta(5.0, $this->import("\xEF\xBB\xBF" . $track, 'bom.gpx')->getDistance(), 0.01);
        $this->assertEqualsWithDelta(5.0, $this->import(str_replace(' encoding="UTF-8"', " encoding = 'utf-8' standalone=\"yes\"", $track), 'locker.gpx')->getDistance(), 0.01);
        $this->assertEqualsWithDelta(5.0, $this->import("\n" . substr($track, (int) strpos($track, '<gpx')), 'ohne-deklaration.gpx')->getDistance(), 0.01);
    }

    public function testEbcdicIsRejected(): void
    {
        // libxml erkennt EBCDIC an den ersten vier Bytes; in den Rohbytes steht dann weder „<?xml“ noch „<!DOCTYPE“.
        $ebcdic = @iconv('UTF-8', 'IBM037', str_replace('encoding="UTF-8"', 'encoding="IBM037"', self::withDtd(RouteTestFiles::track())));

        if (!is_string($ebcdic) || '' === $ebcdic) {
            $this->markTestSkipped('iconv kennt IBM037 hier nicht.');
        }

        $this->assertStringStartsWith("\x4C\x6F\xA7\x94", $ebcdic);
        $this->assertStringNotContainsString("\0", $ebcdic);
        $this->assertRejectedForItsEncoding($ebcdic, 'ebcdic.gpx');
        $this->assertRejectedForItsEncoding((string) gzencode($ebcdic), 'ebcdic.gpx.gz');
    }

    private static function withDtd(string $gpx): string
    {
        return str_replace(['<gpx ', '<trkseg>'], ['<!DOCTYPE gpx [<!ENTITY a "Entitaet">]><gpx ', '<desc>&a;</desc><trkseg>'], $gpx);
    }

    private function assertRejected(string $message, string $content, string $name): void
    {
        try {
            $this->import($content, $name);
            $this->fail(sprintf('„%s“ darf nicht angenommen werden.', $name));
        } catch (PlannedRouteImportException $exception) {
            $this->assertSame($message, $exception->getMessage(), $name);
        }
    }

    /**
     * Ohne Vergleich der Meldung: Wer die Datei ablehnt — der Importer oder schon der
     * TrackFileNormalizer —, ist für die Sicherheit gleich, und beide sagen es anders.
     */
    private function assertRejectedForItsEncoding(string $content, string $name): void
    {
        try {
            $route = $this->import($content, $name);
            $this->fail(sprintf('„%s“ darf nicht angenommen werden (Titel „%s“).', $name, $route->getTitle()));
        } catch (PlannedRouteImportException $exception) {
            $this->assertStringNotContainsString('DTD', $exception->getMessage(), $name);
        }
    }

    private function import(string $content, string $name, ?string $title = null, ?User $user = null): PlannedRoute
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'route_');
        file_put_contents($file, $content);
        $this->files[] = $file;

        $importer = new PlannedRouteImporter(
            new TrackFileNormalizer(new FitToGpxConverter(), new TcxToGpxConverter()),
            new GpxPointReader(),
            new RoutePointReader(),
        );

        return $importer->import($user ?? new User(), $file, $name, $title);
    }
}
