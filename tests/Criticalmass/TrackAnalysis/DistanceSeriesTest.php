<?php declare(strict_types=1);

namespace Tests\Criticalmass\TrackAnalysis;

use App\Criticalmass\PlannedRoute\RouteGeometry;
use App\Criticalmass\PlannedRoute\RoutePoint;
use App\Criticalmass\TrackAnalysis\DistanceSeries;
use App\Criticalmass\TrackAnalysis\TrackAnalyzer;
use phpGPX\Models\Point;
use PHPUnit\Framework\TestCase;

class DistanceSeriesTest extends TestCase
{
    public function testThereAreNeverMoreBucketsThanPoints(): void
    {
        $this->assertSame(400, DistanceSeries::MAX_BUCKETS);
        $this->assertSame(400, DistanceSeries::buckets(20000));
        $this->assertSame(400, DistanceSeries::buckets(400));
        $this->assertSame(7, DistanceSeries::buckets(7));
        $this->assertSame(10, DistanceSeries::buckets(500, 10));
        $this->assertSame(1, DistanceSeries::buckets(0));
    }

    public function testDistancesAreTheMiddleOfEachBucketInKilometers(): void
    {
        $this->assertSame([0.5, 1.5, 2.5, 3.5], DistanceSeries::distances(4000.0, 4));
        $this->assertSame([1.235], DistanceSeries::distances(2469.0, 1));
    }

    public function testValuesAreAveragedPerBucketAndTheLastPointBelongsToTheLastBucket(): void
    {
        $meters = [0.0, 100.0, 499.0, 500.0, 900.0, 1000.0];

        $this->assertSame([15.0, 50.3], DistanceSeries::means($meters, [10, 20, 15.0, 40.25, 50.25, 60.25], 2));
        // Stücke ohne Wert bleiben leer, Punkte ohne Wert zählen nicht mit.
        $this->assertSame([10.0, null, null, 60.0], DistanceSeries::means($meters, [10.0, null, null, null, null, 60.0], 4));
    }

    public function testWithoutDistanceOrWithoutAnyValueThereIsNoSeries(): void
    {
        $this->assertNull(DistanceSeries::means([], [], 4));
        $this->assertNull(DistanceSeries::means([0.0, 0.0], [1.0, 2.0], 2));
        $this->assertNull(DistanceSeries::means([0.0, 100.0], [null, null], 2));
        $this->assertNull(DistanceSeries::means([0.0, 100.0], [1.0, 2.0], 0));
    }

    public function testARecordingAndAPlannedRouteOverTheSameGroundGetTheSameElevationCurve(): void
    {
        // 501 Punkte nach Norden, je rund 11 m und 20 cm höher; mehr Punkte als Stücke.
        $recorded = [];
        $planned = [];

        for ($i = 0; $i <= 500; ++$i) {
            $latitude = 53.0 + $i / 10000;
            $elevation = 20.0 + $i / 5;

            $point = new Point(Point::TRACKPOINT);
            $point->latitude = $latitude;
            $point->longitude = 10.0;
            $point->elevation = $elevation;
            $point->time = new \DateTimeImmutable('@' . (1_700_000_000 + $i * 3));
            $recorded[] = $point;

            $planned[] = new RoutePoint($latitude, 10.0, $elevation);
        }

        $analysis = (new TrackAnalyzer())->analyze($recorded);
        $profile = RouteGeometry::profileSeries($planned);

        $this->assertNotNull($analysis);
        $this->assertNotNull($profile);
        $this->assertCount(DistanceSeries::MAX_BUCKETS, $profile['distance']);
        $this->assertCount(DistanceSeries::MAX_BUCKETS, $analysis->series['distance']);
        $this->assertSame(array_keys($profile['elevation']), array_keys($analysis->series['elevation']));

        // Beide messen die Luftlinie mit eigener Formel. Ein Punkt an der Grenze zweier Stücke
        // kann deshalb im einen oder im anderen landen — mehr Unterschied gibt es nicht.
        foreach ($profile['distance'] as $bucket => $kilometers) {
            $this->assertEqualsWithDelta($analysis->series['distance'][$bucket], $kilometers, 0.005);
            $this->assertEqualsWithDelta($analysis->series['elevation'][$bucket], $profile['elevation'][$bucket], 0.25);
        }
    }
}
