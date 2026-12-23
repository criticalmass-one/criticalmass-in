<?php declare(strict_types=1);

namespace Tests\Criticalmass\Activity\Sensor;

use App\Criticalmass\Activity\Power\PowerCurveCalculator;
use App\Criticalmass\Activity\Sensor\SensorAnalyzer;
use App\Criticalmass\Activity\Sensor\SensorRecordingCodec;
use App\Criticalmass\Geo\FitService\FitToGpxConverter;
use App\Criticalmass\Geo\GpxService\TrackPointSensors;
use App\Criticalmass\Geo\TcxService\TcxToGpxConverter;
use App\Criticalmass\Geo\TrackFile\NoGpsPointsException;
use App\Criticalmass\Geo\TrackFile\TrackFileNormalizer;
use phpGPX\Models\Point;
use PHPUnit\Framework\TestCase;
use Tests\Criticalmass\Activity\ActivityTestFiles;

class SensorRecordingTest extends TestCase
{
    private ?string $file = null;

    protected function tearDown(): void
    {
        if (null !== $this->file) {
            @unlink($this->file);
        }
    }

    public function testAnIndoorFitKeepsItsNumbersThroughStorage(): void
    {
        $points = $this->load(ActivityTestFiles::indoorFit(), 'rolle.fit');
        $codec = new SensorRecordingCodec();
        $restored = $codec->decode($codec->encode($points));

        self::assertCount(601, $restored);
        self::assertNull(get_object_vars($restored[0])['latitude'] ?? null);

        $analysis = (new SensorAnalyzer())->analyze($restored);
        self::assertNotNull($analysis);
        self::assertSame(600, $analysis->elapsedSeconds);
        self::assertSame(600, $analysis->movingSeconds);
        self::assertEqualsWithDelta(6.0, $analysis->distanceKm, 0.001);
        self::assertEqualsWithDelta(36.0, $analysis->averageSpeedKmh, 0.01);
        self::assertSame(140.0, $analysis->heartRate['average'] ?? null);
        self::assertSame(90.0, $analysis->cadence['average'] ?? null);
        self::assertSame(220.0, $analysis->power['average'] ?? null);
        self::assertNull($analysis->elevationGain);
        self::assertCount(400, $analysis->series['time']);
        self::assertArrayNotHasKey('distance', $analysis->series);
        self::assertSame(220, (new PowerCurveCalculator())->calculate($restored)[600] ?? null);
    }

    public function testAnIndoorTcxInGzip(): void
    {
        $xml = '<TrainingCenterDatabase xmlns="http://www.garmin.com/xmlschemas/TrainingCenterDatabase/v2"><Activities><Activity Sport="Biking"><Lap><Track>'
            . '<Trackpoint><Time>2026-01-10T18:00:00Z</Time><HeartRateBpm><Value>120</Value></HeartRateBpm></Trackpoint>'
            . '<Trackpoint><Time>2026-01-10T18:00:10Z</Time><HeartRateBpm><Value>130</Value></HeartRateBpm></Trackpoint>'
            . '</Track></Lap></Activity></Activities></TrainingCenterDatabase>';

        $analysis = (new SensorAnalyzer())->analyze($this->load((string) gzencode($xml), 'rolle.tcx.gz'));

        self::assertNotNull($analysis);
        self::assertSame(10, $analysis->elapsedSeconds);
        self::assertSame(125.0, $analysis->heartRate['average'] ?? null);
        self::assertSame(0.0, $analysis->distanceKm);
        self::assertNull($analysis->averageSpeedKmh);
    }

    public function testAPauseIsElapsedButNotRecordedTime(): void
    {
        $points = [];

        foreach ([0, 10, 20, 620, 630] as $second) {
            $point = new Point(Point::TRACKPOINT);
            $point->time = new \DateTime('@' . (1_700_000_000 + $second));
            TrackPointSensors::apply($point, speedMetersPerSecond: 10.0);
            $points[] = $point;
        }

        $analysis = (new SensorAnalyzer())->analyze($points);

        self::assertNotNull($analysis);
        self::assertSame(630, $analysis->elapsedSeconds);
        self::assertSame(30, $analysis->movingSeconds);
        self::assertEqualsWithDelta(0.3, $analysis->distanceKm, 0.0001);
        self::assertNull((new SensorAnalyzer())->analyze([$points[0]]));
    }

    public function testTracksStillRequireGps(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'sensor_');
        file_put_contents($this->file, ActivityTestFiles::indoorFit());

        $this->expectException(NoGpsPointsException::class);
        $this->normalizer()->normalize($this->file, 'rolle.fit');
    }

    /**
     * @return list<Point>
     */
    private function load(string $content, string $name): array
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'sensor_');
        file_put_contents($this->file, $content);

        return array_values($this->normalizer()->loadSensorFile($this->file, $name)->tracks[0]->segments[0]->points);
    }

    private function normalizer(): TrackFileNormalizer
    {
        return new TrackFileNormalizer(new FitToGpxConverter(), new TcxToGpxConverter());
    }
}
