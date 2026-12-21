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

        TrackFileNormalizer::assertPointLimit(str_repeat('<g:trkpt lat="1" lon="1"/><wpt lat="1" lon="1">', intdiv(TrackFileLimits::MAX_POINTS, 2) + 1), 'gpx');
    }

    public function testTcxWithTooManyPointsIsRejected(): void
    {
        $this->expectExceptionMessage(TrackFileLimits::tooManyPointsMessage());

        TrackFileNormalizer::assertPointLimit(str_repeat('<Trackpoint><Time>x</Time></Trackpoint>', TrackFileLimits::MAX_POINTS + 1), 'tcx');
    }

    public function testPointLimitDoesNotMatchSimilarElementNames(): void
    {
        TrackFileNormalizer::assertPointLimit(str_repeat('<trkptx/><trkseg/>', TrackFileLimits::MAX_POINTS + 1), 'gpx');

        $this->addToAssertionCount(1);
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
