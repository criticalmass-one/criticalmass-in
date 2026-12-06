<?php declare(strict_types=1);

namespace Tests\Criticalmass\RideProfile;

use App\Criticalmass\CriticalMaps\CriticalMapsTraceClient;
use App\Criticalmass\Geo\GpxService\GpxServiceInterface;
use App\Criticalmass\RideProfile\RideProfileBuilder;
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
    private function ride(): Ride
    {
        $city = (new City())->setCity('Hamburg')->setTimezone('Europe/Berlin');
        $city->addSlug((new CitySlug())->setSlug('hamburg')->setCity($city));

        return (new Ride())->setCity($city)->setDateTime(new \DateTime('2026-11-27 18:00:00', new \DateTimeZone('UTC')));
    }

    private function track(Ride $ride, float $distance, string $filename): Track
    {
        $track = new Track();
        $track->setDistance($distance);
        $track->setTrackFilename($filename);
        $track->setRide($ride);
        $ride->addTrack($track);

        return $track;
    }

    private static function point(float $latitude, float $longitude, ?float $elevation, string $time): Point
    {
        $point = new Point(Point::TRACKPOINT);
        $point->latitude = $latitude;
        $point->longitude = $longitude;
        $point->elevation = $elevation;
        $point->time = new \DateTime($time);

        return $point;
    }

    /**
     * @param array<string, list<Point>> $pointsByFile
     */
    private function builder(array $pointsByFile, ?MockHttpClient $http = null): RideProfileBuilder
    {
        $gpx = $this->createStub(GpxServiceInterface::class);
        $gpx->method('getPointsInRange')->willReturnCallback(static fn (Track $track): array => $pointsByFile[$track->getTrackFilename()] ?? []);

        $client = new CriticalMapsTraceClient($http ?? new MockHttpClient(), new ArrayAdapter(), new NullLogger(), 'https://criticalmaps.test');

        return new RideProfileBuilder($gpx, new ArrayAdapter(), $client, new NullLogger());
    }

    /**
     * Punkte nach Osten, je etwa 1,11 km (0,01° Länge am Äquator), je 4 Minuten.
     *
     * @param list<?float> $elevations
     *
     * @return list<Point>
     */
    private static function eastwards(array $elevations): array
    {
        $points = [];

        foreach ($elevations as $index => $elevation) {
            $points[] = self::point(0.0, $index * 0.01, $elevation, sprintf('2026-11-27 18:%02d:00', $index * 4));
        }

        return $points;
    }

    public function testDistanceSpeedAndElevationGainAreCalculated(): void
    {
        $ride = $this->ride();
        $this->track($ride, 3.3, 'a.gpx');

        $profile = $this->builder(['a.gpx' => self::eastwards([10.0, 11.0, 20.0, 15.0])])->build($ride)['profile'];

        self::assertNotNull($profile);
        self::assertEqualsWithDelta(3.3, $profile['distanceKilometers'], 0.1);
        self::assertCount(4, $profile['points']);
        self::assertNull($profile['points'][0][2], 'Der erste Punkt hat kein Tempo.');
        self::assertEqualsWithDelta(16.7, $profile['points'][1][2], 0.2, '1,11 km in 4 Minuten');
        // 10 → 11 ist Rauschen (< 2 m), 11 → 20 zählt ab dem letzten gezählten Stand (10): +10, danach bergab.
        self::assertSame(10, $profile['elevationGain']);
    }

    public function testImplausibleSpeedsAreDropped(): void
    {
        $ride = $this->ride();
        $this->track($ride, 2.2, 'jump.gpx');
        $points = [
            self::point(0.0, 0.0, null, '2026-11-27 18:00:00'),
            self::point(0.0, 0.02, null, '2026-11-27 18:00:30'),
        ];

        $profile = $this->builder(['jump.gpx' => $points])->build($ride)['profile'];

        self::assertNull($profile['points'][1][2]);
        self::assertNull($profile['elevationGain'], 'Ohne Höhenangaben kein Anstieg.');
    }

    public function testTheMedianTrackByDistanceIsUsed(): void
    {
        $ride = $this->ride();
        $this->track($ride, 30.0, 'long.gpx');
        $this->track($ride, 10.0, 'short.gpx');
        $this->track($ride, 18.0, 'middle.gpx');
        $this->track($ride, 25.0, 'deleted.gpx')->setDeleted(true);

        $profile = $this->builder([
            'long.gpx' => self::eastwards([0.0, 0.0, 0.0, 0.0, 0.0]),
            'short.gpx' => self::eastwards([0.0, 0.0]),
            'middle.gpx' => self::eastwards([0.0, 0.0, 0.0]),
        ])->build($ride)['profile'];

        self::assertCount(3, $profile['points']);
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
