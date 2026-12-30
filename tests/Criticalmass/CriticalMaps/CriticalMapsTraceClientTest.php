<?php declare(strict_types=1);

namespace Tests\Criticalmass\CriticalMaps;

use App\Criticalmass\CriticalMaps\CriticalMapsTraceClient;
use App\Entity\City;
use App\Entity\CitySlug;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

class CriticalMapsTraceClientTest extends TestCase
{
    private function city(): City
    {
        $city = (new City())->setCity('Hamburg');
        $slug = (new CitySlug())->setSlug('hamburg')->setCity($city);
        $city->addSlug($slug)->setMainSlug($slug);

        return $city;
    }

    /**
     * @param list<array<string, mixed>> $rides
     *
     * @return array<string, mixed>
     */
    private static function body(array $rides): array
    {
        return ['citySlug' => 'hamburg', 'rides' => $rides];
    }

    /**
     * @return array<string, mixed>
     */
    private static function confirmedRide(int $id, string $start): array
    {
        return [
            'rideId' => $id,
            'rideStart' => $start,
            'confirmed' => true,
            'deviceCount' => 7,
            'route' => ['polyline' => '_p~iF~ps|U_ulLnnqC', 'lengthMeters' => 18250, 'startedAt' => $start, 'endedAt' => $start],
        ];
    }

    public function testItParsesConfirmedAndUnconfirmedRides(): void
    {
        $requests = [];
        $http = new MockHttpClient(function (string $method, string $url) use (&$requests) {
            $requests[] = $url;

            return new JsonMockResponse(self::body([
                self::confirmedRide(101, '2026-11-27T18:00:00Z'),
                ['rideId' => 102, 'rideStart' => '2026-10-30T18:00:00Z', 'confirmed' => false, 'deviceCount' => 0, 'route' => null],
            ]));
        });

        $client = new CriticalMapsTraceClient($http, new ArrayAdapter(), new NullLogger(), 'https://criticalmaps.example/');
        $traces = $client->cityTraces($this->city(), new \DateTime('2026-01-01'), new \DateTime('2026-12-31'));

        self::assertSame([101, 102], array_keys($traces));
        self::assertTrue($traces[101]->confirmed);
        self::assertSame(7, $traces[101]->deviceCount);
        self::assertSame(18250, $traces[101]->routeLengthMeters);
        self::assertFalse($traces[102]->confirmed);
        self::assertNull($traces[102]->routePolyline);
        self::assertSame('2026-11-27T18:00:00+00:00', $traces[101]->rideStart->format(\DATE_ATOM));

        self::assertCount(1, $requests);
        self::assertSame('https://criticalmaps.example/api/city/hamburg/traces?from=2026-01-01&until=2026-12-31', $requests[0]);
    }

    public function testLongRangesAreSplitIntoYears(): void
    {
        $requests = [];
        $http = new MockHttpClient(function (string $method, string $url) use (&$requests) {
            $requests[] = $url;

            return new JsonMockResponse(self::body([]));
        });

        $client = new CriticalMapsTraceClient($http, new ArrayAdapter(), new NullLogger(), 'https://criticalmaps.example');
        $client->cityTraces($this->city(), new \DateTime('2025-07-17'), new \DateTime('2027-01-31'));

        self::assertSame([
            'https://criticalmaps.example/api/city/hamburg/traces?from=2025-07-17&until=2026-07-16',
            'https://criticalmaps.example/api/city/hamburg/traces?from=2026-07-17&until=2027-01-31',
        ], $requests);
    }

    public function testResultsAreCached(): void
    {
        $calls = 0;
        $http = new MockHttpClient(function () use (&$calls) {
            ++$calls;

            return new JsonMockResponse(self::body([self::confirmedRide(101, '2026-11-27T18:00:00Z')]));
        });

        $client = new CriticalMapsTraceClient($http, new ArrayAdapter(), new NullLogger(), 'https://criticalmaps.example');
        $client->cityTraces($this->city(), new \DateTime('2026-01-01'), new \DateTime('2026-12-31'));
        $client->cityTraces($this->city(), new \DateTime('2026-01-01'), new \DateTime('2026-12-31'));

        self::assertSame(1, $calls);
    }

    /** @return iterable<string, array{MockResponse}> */
    public static function outages(): iterable
    {
        yield 'server error' => [new MockResponse('', ['http_code' => 502])];
        yield 'too many requests' => [new MockResponse('', ['http_code' => 429])];
        yield 'no connection' => [new MockResponse('', ['error' => 'timeout'])];
        yield 'no JSON' => [new MockResponse('<html>')];
    }

    #[DataProvider('outages')]
    public function testAfterAnOutageAllCitiesPauseForAMinute(MockResponse $outage): void
    {
        $calls = 0;
        $http = new MockHttpClient(function () use (&$calls, $outage): MockResponse {
            return match (++$calls) {
                1, 3 => new JsonMockResponse(self::body([self::confirmedRide(101, '2026-11-27T18:00:00Z')])),
                default => $outage,
            };
        });
        $clock = new MockClock('2026-12-01 12:00:00');
        $client = new CriticalMapsTraceClient($http, new ArrayAdapter(clock: $clock), new NullLogger(), 'https://criticalmaps.example');
        $traces = fn (string $from, string $until): array => $client->cityTraces($this->city(), new \DateTime($from), new \DateTime($until));

        self::assertCount(1, $traces('2026-01-01', '2026-12-31'));
        // Drei Jahresstuecke, aber nur ein Versuch.
        self::assertSame([], $traces('2023-01-01', '2025-12-31'));
        self::assertSame(2, $calls);
        self::assertSame([], $traces('2022-01-01', '2022-12-31'));
        self::assertCount(1, $traces('2026-01-01', '2026-12-31'), 'Der Cache antwortet weiter.');
        self::assertSame(2, $calls);

        $clock->sleep(61);
        self::assertCount(1, $traces('2022-01-01', '2022-12-31'));
        self::assertSame(3, $calls);
    }

    public function testARefusedRequestIsRememberedWithoutPausingOthers(): void
    {
        $urls = [];
        $http = new MockHttpClient(function (string $method, string $url) use (&$urls): MockResponse {
            $urls[] = $url;

            return new MockResponse('{}', ['http_code' => 404]);
        });
        $client = new CriticalMapsTraceClient($http, new ArrayAdapter(), new NullLogger(), 'https://criticalmaps.example');

        foreach (['2026', '2026', '2025'] as $year) {
            self::assertSame([], $client->cityTraces($this->city(), new \DateTime($year . '-01-01'), new \DateTime($year . '-12-31')));
        }

        self::assertCount(2, $urls);
    }

    public function testAnUnreadableRideDoesNotHideTheOthers(): void
    {
        $http = new MockHttpClient(new JsonMockResponse(self::body([
            self::confirmedRide(101, '2026-11-27T18:00:00Z'),
            self::confirmedRide(102, 'kein Datum'),
            ['rideStart' => '2026-11-27T18:00:00Z'],
            ['rideId' => ['x'], 'rideStart' => []],
            self::confirmedRide(103, '2026-11-28T18:00:00Z'),
        ])));
        $client = new CriticalMapsTraceClient($http, new ArrayAdapter(), new NullLogger(), 'https://criticalmaps.example');

        self::assertSame([101, 103], array_keys($client->cityTraces($this->city(), new \DateTime('2026-01-01'), new \DateTime('2026-12-31'))));
    }

    public function testTheWholeRequestIsLimitedInTime(): void
    {
        $options = [];
        $http = new MockHttpClient(function (string $method, string $url, array $given) use (&$options): MockResponse {
            $options = $given;

            return new JsonMockResponse(self::body([]));
        });
        (new CriticalMapsTraceClient($http, new ArrayAdapter(), new NullLogger(), 'https://criticalmaps.example'))
            ->cityTraces($this->city(), new \DateTime('2026-01-01'), new \DateTime('2026-12-31'));

        self::assertGreaterThan(0, $options['max_duration']);
        self::assertLessThanOrEqual(10, $options['max_duration']);
    }
}
