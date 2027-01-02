<?php declare(strict_types=1);

namespace Tests\Criticalmass\TrackAnalysis;

use App\Criticalmass\Geo\FitService\FitToGpxConverter;
use App\Criticalmass\Geo\GpxService\TrackPointSensors;
use App\Criticalmass\TrackAnalysis\TrackAnalyzer;
use phpGPX\Models\Point;
use phpGPX\phpGPX;
use PHPUnit\Framework\TestCase;

class TrackAnalyzerTest extends TestCase
{
    /** Ein Breitengrad-Hundertstel sind rund 1.112 m. */
    private const float METERS_PER_HUNDREDTH = 1111.95;

    public function testSteadyRideGivesDistanceSpeedAndBestEfforts(): void
    {
        // 20 km/h, ein Punkt je 10 s, 12 km nach Norden.
        $points = $this->line(count: 217, secondsApart: 10, kmh: 20.0);

        $analysis = (new TrackAnalyzer())->analyze($points);

        self::assertNotNull($analysis);
        self::assertEqualsWithDelta(12.0, $analysis->distanceKm, 0.01);
        self::assertSame(2160, $analysis->elapsedSeconds);
        self::assertSame(2160, $analysis->movingSeconds);
        self::assertEqualsWithDelta(20.0, $analysis->averageSpeedKmh, 0.01);
        self::assertEqualsWithDelta(20.0, $analysis->maxSpeedKmh, 0.01);

        self::assertSame([1, 5, 10], array_column($analysis->bestEfforts, 'kilometers'), 'Keine Bestzeit über 20 km bei 12 km Strecke.');
        self::assertEqualsWithDelta(180, $analysis->bestEfforts[0]['seconds'], 10);
        self::assertEqualsWithDelta(1800, $analysis->bestEfforts[2]['seconds'], 10);

        self::assertNull($analysis->heartRate);
        self::assertFalse($analysis->hasSensorData());
        self::assertArrayNotHasKey('heartRate', $analysis->series);
        self::assertCount(217, $analysis->series['distance']);
        self::assertCount(217, $analysis->series['speed']);
    }

    public function testStopsCountAsElapsedButNotMovingTime(): void
    {
        $points = array_merge(
            $this->line(count: 61, secondsApart: 10, kmh: 18.0),
            // Zehn Minuten Warten an der Ampel, die Zeit läuft, der Ort bleibt.
            $this->line(count: 60, secondsApart: 10, kmh: 0.0, startSecond: 610, startMeters: 3000.0),
        );

        $analysis = (new TrackAnalyzer())->analyze($points);

        self::assertNotNull($analysis);
        self::assertSame(1200, $analysis->elapsedSeconds);
        self::assertSame(600, $analysis->movingSeconds);
        self::assertEqualsWithDelta(18.0, $analysis->averageSpeedKmh, 0.05);
    }

    public function testGpsJumpIsIgnored(): void
    {
        $points = $this->line(count: 100, secondsApart: 5, kmh: 25.0);
        // Ein Ausreißer 5 km daneben und zurück.
        $points[50]->latitude += 0.045;

        $analysis = (new TrackAnalyzer())->analyze($points);

        self::assertNotNull($analysis);
        self::assertLessThan(3.5, $analysis->distanceKm);
        self::assertLessThanOrEqual(80.0, $analysis->maxSpeedKmh);
    }

    public function testElevationGainIgnoresNoise(): void
    {
        $points = $this->line(count: 200, secondsApart: 5, kmh: 15.0);

        foreach ($points as $index => $point) {
            // 50 m gleichmäßiger Anstieg, darüber 1 m Zittern.
            $point->elevation = 50.0 + $index * 0.25 + ($index % 2 ? 1.0 : 0.0);
        }

        $analysis = (new TrackAnalyzer())->analyze($points);

        self::assertNotNull($analysis);
        self::assertEqualsWithDelta(50.0, $analysis->elevationGain, 3.5);
        self::assertArrayHasKey('elevation', $analysis->series);
    }

    public function testSensorValuesAreSummarisedAndSeries(): void
    {
        $points = $this->line(count: 120, secondsApart: 5, kmh: 22.0);

        foreach ($points as $index => $point) {
            TrackPointSensors::apply($point, heartRate: 140.0 + $index % 20, cadence: 0 === $index % 10 ? 0.0 : 85.0, temperature: 12.0 + $index / 60, power: 200.0);
        }

        // Über GPX gespeichert und gelesen, wie auf der Seite.
        $gpx = (new phpGPX())->parse($this->wrap($points)->toXML()->saveXML());
        $analysis = (new TrackAnalyzer())->analyze($gpx->tracks[0]->getPoints());

        self::assertNotNull($analysis);
        self::assertTrue($analysis->hasSensorData());
        self::assertSame(159.0, $analysis->heartRate['max']);
        self::assertEqualsWithDelta(85.0, $analysis->cadence['average'], 0.01, 'Stillstehende Kurbel zählt nicht in den Schnitt.');
        self::assertEqualsWithDelta(200.0, $analysis->power['average'], 0.01);
        self::assertEqualsWithDelta(12.0, $analysis->temperature['min'], 0.01);
        self::assertArrayHasKey('heartRate', $analysis->series);
        self::assertArrayHasKey('power', $analysis->series);
    }

    public function testRealFitFile(): void
    {
        $gpx = (new FitToGpxConverter())->convertFileToGpxFile(__DIR__ . '/../Geo/FitService/fixtures/road-cycling.fit');

        $analysis = (new TrackAnalyzer())->analyze($gpx->tracks[0]->getPoints());

        self::assertNotNull($analysis);
        self::assertGreaterThan(10, $analysis->distanceKm);
        self::assertNotNull($analysis->heartRate);
        self::assertNotNull($analysis->temperature);
        self::assertGreaterThan(0, $analysis->elevationGain);
    }

    public function testTooFewPoints(): void
    {
        self::assertNull((new TrackAnalyzer())->analyze($this->line(count: 1, secondsApart: 10, kmh: 20.0)));
    }

    /**
     * @return list<Point>
     */
    private function line(int $count, int $secondsApart, float $kmh, int $startSecond = 0, float $startMeters = 0.0): array
    {
        $points = [];
        $metersApart = $kmh / 3.6 * $secondsApart;

        for ($i = 0; $i < $count; ++$i) {
            $point = new Point(Point::TRACKPOINT);
            $point->latitude = 53.5 + ($startMeters + $i * $metersApart) / self::METERS_PER_HUNDREDTH / 100;
            $point->longitude = 10.0;
            $point->time = new \DateTime('@' . (1_790_000_000 + $startSecond + $i * $secondsApart));
            $points[] = $point;
        }

        return $points;
    }

    /**
     * @param list<Point> $points
     */
    private function wrap(array $points): \phpGPX\Models\GpxFile
    {
        $segment = new \phpGPX\Models\Segment();
        $segment->points = $points;
        $track = new \phpGPX\Models\Track();
        $track->segments[] = $segment;
        $file = new \phpGPX\Models\GpxFile();
        $file->tracks[] = $track;

        return $file;
    }

    public function testValuesOutsideTheFrameAreNotMeasured(): void
    {
        $points = $this->line(count: 100, secondsApart: 5, kmh: 20.0);

        foreach ($points as $i => $point) {
            $point->elevation = 40.0 + $i % 2;
        }

        $points[10]->elevation = \INF;
        $points[11]->elevation = \NAN;
        $points[12]->elevation = 1e300;

        $analysis = (new TrackAnalyzer())->analyze($points);

        self::assertNotNull($analysis);
        self::assertNotFalse(json_encode($analysis->series));
        self::assertLessThanOrEqual(41.0, max(array_filter($analysis->series['elevation'], is_numeric(...))));
    }
}
