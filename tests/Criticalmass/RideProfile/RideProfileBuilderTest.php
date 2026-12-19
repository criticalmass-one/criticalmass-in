<?php declare(strict_types=1);

namespace Tests\Criticalmass\RideProfile;

use App\Criticalmass\CriticalMaps\CriticalMapsTraceClient;
use App\Criticalmass\Geo\GpxService\GpxServiceInterface;
use App\Criticalmass\RideProfile\RideProfileBuilder;
use App\Criticalmass\TrackAnalysis\TrackAnalysisProvider;
use App\Criticalmass\TrackAnalysis\TrackAnalyzer;
use App\Entity\City;
use App\Entity\CitySlug;
use App\Entity\Ride;
use App\Entity\Track;
use phpGPX\Models\Point;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

class RideProfileBuilderTest extends TestCase
{
    private int $nextTrackId = 1;

    private function ride(): Ride
    {
        $city = (new City())->setCity('Hamburg')->setTimezone('Europe/Berlin');
        $city->addSlug((new CitySlug())->setSlug('hamburg')->setCity($city));

        return (new Ride())->setCity($city)->setDateTime(new \DateTime('2026-11-27 18:00:00', new \DateTimeZone('UTC')));
    }

    private function track(Ride $ride, float $distance, string $filename): Track
    {
        $track = new Track();
        (new \ReflectionProperty(Track::class, 'id'))->setValue($track, $this->nextTrackId++);
        $track->setDistance($distance);
        $track->setTrackFilename($filename);
        $track->setRide($ride);
        $ride->addTrack($track);

        return $track;
    }

    /**
     * @param array<string, list<Point>> $pointsByFile
     */
    private function builder(array $pointsByFile, ?MockHttpClient $http = null): RideProfileBuilder
    {
        $gpx = $this->createStub(GpxServiceInterface::class);
        $lookup = static fn (Track $track): array => $pointsByFile[$track->getTrackFilename()] ?? [];
        $gpx->method('getPoints')->willReturnCallback($lookup);
        $gpx->method('getPointsInRange')->willReturnCallback($lookup);

        $provider = new TrackAnalysisProvider($gpx, new TrackAnalyzer(), new ArrayAdapter(), new NullLogger());
        $client = new CriticalMapsTraceClient($http ?? new MockHttpClient(), new ArrayAdapter(), new NullLogger(), 'https://criticalmaps.test');

        return new RideProfileBuilder($provider, $client, new NullLogger());
    }

    /**
     * Punkte nach Osten, alle zehn Sekunden etwa 55,6 m (0,0005° Länge am Äquator), also gut 20 km/h.
     *
     * @param list<?float> $elevations
     *
     * @return list<Point>
     */
    private static function eastwards(array $elevations): array
    {
        $points = [];
        $start = new \DateTimeImmutable('2026-11-27 18:00:00', new \DateTimeZone('UTC'));

        foreach ($elevations as $index => $elevation) {
            $point = new Point(Point::TRACKPOINT);
            $point->latitude = 0.0;
            $point->longitude = $index * 0.0005;
            $point->elevation = $elevation;
            $point->time = \DateTime::createFromImmutable($start->modify(sprintf('+%d seconds', $index * 10)));
            $points[] = $point;
        }

        return $points;
    }

    public function testProfileComesFromTheTrackAnalysis(): void
    {
        $ride = $this->ride();
        $this->track($ride, 3.3, 'a.gpx');
        // 10 → 11 ist Rauschen, 11 → 20 zählt ab dem Bezugswert 10: +10.
        $points = self::eastwards([...array_fill(0, 20, 10.0), ...array_fill(0, 20, 11.0), ...array_fill(0, 21, 20.0)]);

        $profile = $this->builder(['a.gpx' => $points])->build($ride)['profile'];
        $analysis = (new TrackAnalyzer())->analyze($points);

        self::assertNotNull($profile);
        self::assertNotNull($analysis);
        self::assertSame(1, $profile['trackId']);
        self::assertSame(round($analysis->distanceKm, 1), $profile['distanceKilometers']);
        self::assertEqualsWithDelta(3.3, $profile['distanceKilometers'], 0.1);
        self::assertSame(10, $profile['elevationGain']);
        self::assertCount(count($analysis->series['distance']), $profile['points']);
        self::assertEqualsWithDelta(20.0, $profile['points'][30][2], 0.5, 'gut 55 m in 10 Sekunden');
        self::assertSame(20.0, $profile['points'][60][1]);
    }

    public function testWithoutElevationThereIsNoElevationGain(): void
    {
        $ride = $this->ride();
        $this->track($ride, 1.0, 'flat.gpx');

        $profile = $this->builder(['flat.gpx' => self::eastwards(array_fill(0, 20, null))])->build($ride)['profile'];

        self::assertNotNull($profile);
        self::assertNull($profile['elevationGain'], 'Ohne Höhenangaben kein Anstieg.');
        self::assertNull($profile['points'][0][1]);
        self::assertNotNull($profile['points'][0][2]);
    }

    public function testTheMedianTrackByDistanceIsUsed(): void
    {
        $ride = $this->ride();
        $this->track($ride, 30.0, 'long.gpx');
        $this->track($ride, 10.0, 'short.gpx');
        $this->track($ride, 18.0, 'middle.gpx');
        $this->track($ride, 25.0, 'deleted.gpx')->setDeleted(true);

        $profile = $this->builder([
            'long.gpx' => self::eastwards(array_fill(0, 50, 0.0)),
            'short.gpx' => self::eastwards(array_fill(0, 20, 0.0)),
            'middle.gpx' => self::eastwards(array_fill(0, 30, 0.0)),
            'deleted.gpx' => self::eastwards(array_fill(0, 40, 0.0)),
        ])->build($ride)['profile'];

        self::assertNotNull($profile);
        self::assertSame(3, $profile['trackId']);
        self::assertCount(30, $profile['points']);
    }

    public function testWithoutTracksThereIsNoProfileButCriticalMapsStillCounts(): void
    {
        $ride = $this->ride();
        (new \ReflectionProperty(Ride::class, 'id'))->setValue($ride, 4711);

        $http = new MockHttpClient(new JsonMockResponse(['rides' => [[
            'rideId' => 4711,
            'rideStart' => '2026-11-27T18:00:00Z',
            'confirmed' => true,
            'deviceCount' => 8,
            'route' => ['polyline' => 'x', 'lengthMeters' => 14250],
        ]]]));

        $result = $this->builder([], $http)->build($ride);

        self::assertNull($result['profile']);
        self::assertSame(['devices' => 8, 'routeKilometers' => 14.3], $result['criticalMaps']);
    }
}
