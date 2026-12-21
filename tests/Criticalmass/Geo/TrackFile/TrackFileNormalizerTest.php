<?php declare(strict_types=1);

namespace Tests\Criticalmass\Geo\TrackFile;

use App\Criticalmass\Geo\FitService\FitToGpxConverter;
use App\Criticalmass\Geo\FitService\FitToGpxConverterInterface;
use App\Criticalmass\Geo\TcxService\TcxToGpxConverter;
use App\Criticalmass\Geo\TrackFile\TrackFileLimits;
use App\Criticalmass\Geo\TrackFile\TrackFileNormalizer;
use PHPUnit\Framework\TestCase;
use Tests\Criticalmass\Geo\FitService\FitFileBuilder;

/**
 * Grenzen aus Fund G1/G4: Jede Track-Datei wird vor dem Parsen auf Größe, entpackte
 * Größe und Punktzahl geprüft, und auf der Tourseite nur einmal umgewandelt.
 */
class TrackFileNormalizerTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    public function testCraftedFitGzIsRejectedInUnderASecond(): void
    {
        $path = $this->file(gzencode(FitFileBuilder::tinyRecords(TrackFileLimits::MAX_POINTS + 1), 9), '.fit.gz');
        self::assertLessThan(5_000, filesize($path));

        $start = microtime(true);

        try {
            $this->normalizer()->normalize($path, 'evil.fit.gz');
            self::fail('The crafted file must be rejected.');
        } catch (\RuntimeException $exception) {
            self::assertSame(TrackFileLimits::tooManyPointsMessage(), $exception->getMessage());
        }

        self::assertLessThan(1.0, microtime(true) - $start);
    }

    public function testFitGzBombIsStoppedWhileUnpacking(): void
    {
        // 11 MB Nullen packen sich auf wenige KB; FIT darf entpackt höchstens 10 MB groß sein.
        $path = $this->file(gzencode(str_repeat("\x00", TrackFileLimits::maxContentBytes('fit') + 1024 * 1024), 9), '.fit.gz');

        $this->expectExceptionMessage(TrackFileLimits::tooLargeMessage(TrackFileLimits::maxContentBytes('fit')));

        $this->normalizer()->normalize($path, 'bomb.fit.gz');
    }

    public function testGpxGzBombIsStoppedWhileUnpacking(): void
    {
        $path = $this->file(gzencode(str_repeat(' ', TrackFileLimits::maxContentBytes('gpx') + 1024 * 1024), 9), '.gpx.gz');

        $this->expectExceptionMessage(TrackFileLimits::tooLargeMessage(TrackFileLimits::maxContentBytes('gpx')));

        $this->normalizer()->loadGpxFile($path, 'bomb.gpx.gz');
    }

    public function testUncompressedFitAboveTheFitLimitIsRejectedBeforeParsing(): void
    {
        $path = $this->file(str_repeat("\x00", TrackFileLimits::maxContentBytes('fit') + 1), '.fit');

        $this->expectExceptionMessage(TrackFileLimits::tooLargeMessage(TrackFileLimits::maxContentBytes('fit')));

        $this->normalizer()->normalize($path, 'big.fit');
    }

    public function testUploadAboveTheUploadLimitIsRejectedBeforeReading(): void
    {
        $path = $this->file(str_repeat(' ', TrackFileLimits::MAX_UPLOAD_BYTES + 1), '.gpx.gz');

        $this->expectExceptionMessage(TrackFileLimits::tooLargeMessage(TrackFileLimits::MAX_UPLOAD_BYTES));

        $this->normalizer()->normalize($path, 'big.gpx.gz');
    }

    public function testGpxWithTooManyPointsIsRejectedBeforeParsing(): void
    {
        $point = '<trkpt lat="53.5" lon="10.0"><time>2024-06-01T19:00:00Z</time></trkpt>';
        $gpx = '<?xml version="1.0"?><gpx version="1.1" creator="test"><trk><trkseg>' . str_repeat($point, TrackFileLimits::MAX_POINTS + 1) . '</trkseg></trk></gpx>';
        $path = $this->file(gzencode($gpx, 9), '.gpx.gz');

        $start = microtime(true);

        foreach (['normalize', 'loadGpxFile'] as $method) {
            try {
                $this->normalizer()->{$method}($path, 'many.gpx.gz');
                self::fail(sprintf('%s() must reject the file.', $method));
            } catch (\RuntimeException $exception) {
                self::assertSame(TrackFileLimits::tooManyPointsMessage(), $exception->getMessage());
            }
        }

        self::assertLessThan(2.0, microtime(true) - $start);
    }

    public function testPrefixedGpxPointsAndWaypointsCountToo(): void
    {
        $this->expectExceptionMessage(TrackFileLimits::tooManyPointsMessage());

        TrackFileNormalizer::assertXmlLimits(str_repeat('<g:trkpt lat="1" lon="1"/><wpt lat="1" lon="1">', intdiv(TrackFileLimits::MAX_POINTS, 2) + 1), 'gpx');
    }

    public function testTcxWithTooManyPointsIsRejected(): void
    {
        $this->expectExceptionMessage(TrackFileLimits::tooManyPointsMessage());

        TrackFileNormalizer::assertXmlLimits(str_repeat('<Trackpoint><Time>x</Time></Trackpoint>', TrackFileLimits::MAX_POINTS + 1), 'tcx');
    }

    public function testPointLimitDoesNotMatchSimilarElementNames(): void
    {
        TrackFileNormalizer::assertXmlLimits(str_repeat('<trkptx/><rteptx/>', TrackFileLimits::MAX_POINTS + 1), 'gpx');

        $this->addToAssertionCount(1);
    }

    /**
     * Review zu G1: Vier gültige Punkte und dahinter 3 Mio. leere <trk/> — 18 MB, gezippt
     * 26 KB. Die Punktzählung ließ das durch, phpGPX brauchte dafür 1,8 GB.
     */
    public function testGpxWithMillionsOfStructuralElementsIsRejectedBeforeParsing(): void
    {
        $point = '<trkpt lat="53.5" lon="10.0"><time>2024-06-01T19:00:00Z</time></trkpt>';
        $gpx = '<?xml version="1.0"?><gpx version="1.1" creator="test"><trk><trkseg>' . str_repeat($point, 4) . '</trkseg></trk>' . str_repeat('<trk/>', 3_000_000) . '</gpx>';
        $path = $this->file(gzencode($gpx, 9), '.gpx.gz');

        $start = microtime(true);
        memory_reset_peak_usage();
        $memory = memory_get_usage();

        foreach (['normalize', 'loadGpxFile'] as $method) {
            try {
                $this->normalizer()->{$method}($path, 'trk.gpx.gz');
                self::fail(sprintf('%s() must reject the file.', $method));
            } catch (\RuntimeException $exception) {
                self::assertSame(TrackFileLimits::tooComplexMessage(), $exception->getMessage());
            }
        }

        self::assertLessThan(1.0, microtime(true) - $start);
        self::assertLessThan(64 * 1024 * 1024, memory_get_peak_usage() - $memory);
    }

    /**
     * DOM und SimpleXML belegen ihren Speicher in libxml, an memory_limit vorbei: 20 MB
     * leerer Elemente in einer TCX kosteten rund 700 MB.
     */
    public function testTcxWithMillionsOfEmptyElementsIsRejectedBeforeParsing(): void
    {
        $tcx = '<?xml version="1.0"?><TrainingCenterDatabase xmlns="http://www.garmin.com/xmlschemas/TrainingCenterDatabase/v2"><Activities><Activity Sport="Biking">' . str_repeat('<a/>', 4_000_000) . '</Activity></Activities></TrainingCenterDatabase>';
        $path = $this->file(gzencode($tcx, 9), '.tcx.gz');

        $start = microtime(true);

        try {
            $this->normalizer()->normalize($path, 'empty.tcx.gz');
            self::fail('The file must be rejected.');
        } catch (\RuntimeException $exception) {
            self::assertSame(TrackFileLimits::tooComplexMessage(), $exception->getMessage());
        }

        self::assertLessThan(1.0, microtime(true) - $start);
    }

    public function testAttributesCountAsNodes(): void
    {
        $this->expectExceptionMessage(TrackFileLimits::tooComplexMessage());

        TrackFileNormalizer::assertXmlLimits('<gpx ' . implode(' ', array_map(static fn (int $i): string => sprintf('a%d=""', $i), range(1, TrackFileLimits::MAX_XML_NODES))) . '/>', 'gpx');
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function containerProvider(): iterable
    {
        yield 'tracks' => [str_repeat('<trk></trk>', TrackFileLimits::MAX_GPX_TRACKS + 1)];
        yield 'routes and tracks together' => [str_repeat('<trk/><rte/>', intdiv(TrackFileLimits::MAX_GPX_TRACKS, 2) + 1)];
        yield 'segments' => ['<trk>' . str_repeat('<trkseg/>', TrackFileLimits::MAX_GPX_SEGMENTS + 1) . '</trk>'];
        yield 'prefixed links' => [str_repeat('<g:link href="x"/>', TrackFileLimits::MAX_GPX_LINKS + 1)];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('containerProvider')]
    public function testGpxContainersAreLimited(string $body): void
    {
        $this->expectExceptionMessage(TrackFileLimits::tooComplexMessage());

        TrackFileNormalizer::assertXmlLimits('<gpx>' . $body . '</gpx>', 'gpx');
    }

    public function testDoctypeIsRejected(): void
    {
        $this->expectExceptionMessage('DTD');

        TrackFileNormalizer::assertXmlLimits('<?xml version="1.0"?><!DOCTYPE gpx [<!ENTITY a "aaaa">]><gpx>&a;</gpx>', 'gpx');
    }

    /**
     * Was erlaubt bleiben muss: die größte erlaubte Punktzahl mit Höhe und Zeit, und eine
     * 20-MB-Aufzeichnung mit Garmin-Erweiterungen und Einrückung.
     */
    public function testRealisticLargeFilesStayWithinTheNodeLimit(): void
    {
        $plain = '<gpx><trk><trkseg>' . str_repeat('<trkpt lat="53.512345" lon="10.012345"><ele>12.4</ele><time>2024-06-01T19:00:00Z</time></trkpt>', TrackFileLimits::MAX_POINTS) . '</trkseg></trk></gpx>';
        TrackFileNormalizer::assertXmlLimits($plain, 'gpx');

        $garminPoint = <<<'XML'
               <trkpt lat="53.5123450" lon="10.0123450">
                <ele>12.4</ele>
                <time>2024-06-01T19:00:00Z</time>
                <extensions>
                 <gpxtpx:TrackPointExtension>
                  <gpxtpx:atemp>21.0</gpxtpx:atemp>
                  <gpxtpx:hr>120</gpxtpx:hr>
                  <gpxtpx:cad>80</gpxtpx:cad>
                 </gpxtpx:TrackPointExtension>
                </extensions>
               </trkpt>

            XML;
        $garmin = '<gpx xmlns:gpxtpx="http://www.garmin.com/xmlschemas/TrackPointExtension/v1"><metadata><link href="https://connect.garmin.com"/></metadata><trk><trkseg>' . str_repeat($garminPoint, intdiv(TrackFileLimits::maxContentBytes('gpx'), strlen($garminPoint))) . '</trkseg></trk></gpx>';
        TrackFileNormalizer::assertXmlLimits($garmin, 'gpx');

        $this->addToAssertionCount(2);
    }

    public function testSameFileIsConvertedOnlyOncePerRequest(): void
    {
        // Auf der Tourseite liest erst ValidTrackFile die Datei, dann der Controller.
        $path = $this->file(FitFileBuilder::positionRecords(100), '.fit');

        $converter = $this->createMock(FitToGpxConverterInterface::class);
        $converter->expects(self::once())->method('convertFileToXmlString')->willReturn('<gpx/>');

        $normalizer = new TrackFileNormalizer($converter, new TcxToGpxConverter());

        $first = $normalizer->normalize($path, 'ride.fit');
        $second = $normalizer->normalize($path, 'ride.fit');

        self::assertSame($first, $second);
    }

    public function testADifferentFileOrNameIsConvertedAgain(): void
    {
        $first = $this->file(FitFileBuilder::positionRecords(100), '.fit');
        $second = $this->file(FitFileBuilder::positionRecords(101), '.fit');

        $converter = $this->createMock(FitToGpxConverterInterface::class);
        $converter->expects(self::exactly(3))->method('convertFileToXmlString')->willReturn('<gpx/>');

        $normalizer = new TrackFileNormalizer($converter, new TcxToGpxConverter());
        $normalizer->normalize($first, 'ride.fit');
        $normalizer->normalize($second, 'ride.fit');

        $normalizer->reset();
        $normalizer->normalize($second, 'ride.fit');
    }

    public function testRealFitFixtureStillConverts(): void
    {
        $normalized = $this->normalizer()->normalize(__DIR__ . '/../FitService/fixtures/road-cycling.fit', 'road-cycling.fit');

        self::assertSame('fit', $normalized->format);
        self::assertSame(4309, substr_count($normalized->gpxXml, '<trkpt'));
    }

    private function normalizer(): TrackFileNormalizer
    {
        return new TrackFileNormalizer(new FitToGpxConverter(), new TcxToGpxConverter());
    }

    private function file(string $content, string $suffix): string
    {
        $path = FitFileBuilder::write($content, $suffix);
        $this->files[] = $path;

        return $path;
    }
}
