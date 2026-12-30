<?php declare(strict_types=1);

namespace Tests\Criticalmass\Geo\FitService;

use App\Criticalmass\Geo\FitService\FitToGpxConverter;
use App\Criticalmass\Geo\TrackFile\TrackFileLimits;
use phpGPX\Models\GpxFile;
use PHPUnit\Framework\TestCase;

class FitToGpxConverterTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/fixtures/road-cycling.fit';

    public function testConvertsFitFileToGpxWithTrackPoints(): void
    {
        $gpxFile = (new FitToGpxConverter())->convertFileToGpxFile(self::FIXTURE);

        self::assertInstanceOf(GpxFile::class, $gpxFile);
        self::assertCount(1, $gpxFile->tracks);

        $points = $gpxFile->tracks[0]->getPoints();
        self::assertGreaterThan(50, count($points), 'A road-cycling activity should contain many GPS points.');

        $first = $points[0];
        self::assertGreaterThan(-90.0, $first->latitude);
        self::assertLessThan(90.0, $first->latitude);
        self::assertGreaterThan(-180.0, $first->longitude);
        self::assertLessThan(180.0, $first->longitude);
        self::assertNotEquals(0.0, $first->latitude, 'Latitude must be a real, semicircle-converted degree value.');
        self::assertInstanceOf(\DateTimeInterface::class, $first->time);
    }

    public function testPointsAreChronological(): void
    {
        $points = (new FitToGpxConverter())->convertFileToGpxFile(self::FIXTURE)->tracks[0]->getPoints();

        $previousTimestamp = null;
        foreach ($points as $point) {
            $currentTimestamp = $point->time->getTimestamp();

            if ($previousTimestamp !== null) {
                self::assertGreaterThanOrEqual($previousTimestamp, $currentTimestamp, 'Track points must be chronological.');
            }

            $previousTimestamp = $currentTimestamp;
        }
    }

    public function testTrackPointTimesAreInterpretedAsUtc(): void
    {
        // Auf einem nicht-UTC-Server würde eine zeitzonenlose Interpretation die
        // Zeitstempel verschieben. Default-TZ temporär umstellen und prüfen, dass
        // die Punktzeit trotzdem UTC (+00:00) trägt.
        $originalTimezone = date_default_timezone_get();
        date_default_timezone_set('America/New_York');

        try {
            $points = (new FitToGpxConverter())->convertFileToGpxFile(self::FIXTURE)->tracks[0]->getPoints();

            self::assertSame('+00:00', $points[0]->time->format('P'), 'FIT timestamps must be interpreted as UTC.');
        } finally {
            date_default_timezone_set($originalTimezone);
        }
    }

    public function testConvertFileToXmlStringProducesGpxTrackpoints(): void
    {
        $xml = (new FitToGpxConverter())->convertFileToXmlString(self::FIXTURE);

        self::assertStringContainsString('<gpx', $xml);
        self::assertStringContainsString('<trkpt', $xml);
    }

    /**
     * The whole "normalise FIT to GPX on ingest" approach only works if the produced GPX
     * passes App\Validator\Constraint\ValidTrackFile. This replicates its structural
     * checks against the converter output (DB-free); ValidTrackFileValidatorTest runs the
     * real validator against the same fixture.
     */
    public function testConvertedGpxSatisfiesValidTrackFileExpectations(): void
    {
        $xml = (new FitToGpxConverter())->convertFileToXmlString(self::FIXTURE);

        $simpleXml = new \SimpleXMLElement($xml, LIBXML_NONET);

        self::assertNotEmpty($simpleXml->trk->trkseg->trkpt, 'Converted GPX must expose trk/trkseg/trkpt.');

        $pointCount = 0;
        foreach ($simpleXml->trk->trkseg as $segment) {
            foreach ($segment->trkpt as $point) {
                ++$pointCount;
                self::assertMatchesRegularExpression('/^([-]?)([0-9]{1,3})\.([0-9]*)$/', (string) $point['lat']);
                self::assertMatchesRegularExpression('/^([-]?)([0-9]{1,3})\.([0-9]*)$/', (string) $point['lon']);
                self::assertNotEmpty((string) $point->time, 'Each track point must carry a <time> element.');
            }
        }

        self::assertGreaterThan(50, $pointCount, 'ValidTrackFile requires more than 50 points.');
    }

    public function testInvalidFileThrowsRuntimeException(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'notfit');
        file_put_contents($tmpFile, 'this is clearly not a FIT file');

        try {
            $this->expectException(\RuntimeException::class);
            (new FitToGpxConverter())->convertFileToGpxFile($tmpFile);
        } finally {
            @unlink($tmpFile);
        }
    }

    public function testARideOfADayWithAllSensorsIsConverted(): void
    {
        self::assertCount(86_400, $this->convertSensorRecords(86_400)->tracks[0]->segments[0]->points);
    }

    public function testARecordingThatBecomesTooManyXmlNodesIsRejected(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(TrackFileLimits::tooComplexMessage());

        $this->convertSensorRecords(120_000);
    }

    private function convertSensorRecords(int $records): GpxFile
    {
        $body = '';

        for ($i = 0; $i < $records; ++$i) {
            $body .= "\x00" . pack('V', 1_100_000_000 + $i) . pack('V', FitFileBuilder::semicircles(53.5)) . pack('V', FitFileBuilder::semicircles(10.0))
                . pack('v', 2600) . "\x78\x50\x14" . pack('v', 5000) . pack('v', 150);
        }

        $path = FitFileBuilder::write((new FitFileBuilder())
            ->definition(0, 20, [[253, 4, 0x86], [0, 4, 0x85], [1, 4, 0x85], [2, 2, 0x84], [3, 1, 0x02], [4, 1, 0x02], [13, 1, 0x01], [6, 2, 0x84], [7, 2, 0x84]])
            ->raw($body)
            ->build());

        try {
            return (new FitToGpxConverter())->convertFileToGpxFile($path);
        } finally {
            unlink($path);
        }
    }
}
