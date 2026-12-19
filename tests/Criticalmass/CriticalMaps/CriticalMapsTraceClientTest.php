<?php declare(strict_types=1);

namespace Tests\Criticalmass\CriticalMaps;

use App\Criticalmass\CriticalMaps\CriticalMapsTraceClient;
use App\Entity\City;
use App\Entity\CitySlug;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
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

    public function testAnUnreachableServiceYieldsNothingAndIsNotCached(): void
    {
        $responses = [
            new MockResponse('', ['http_code' => 502]),
            new JsonMockResponse(self::body([self::confirmedRide(101, '2026-11-27T18:00:00Z')])),
        ];
        $http = new MockHttpClient($responses);

        $client = new CriticalMapsTraceClient($http, new ArrayAdapter(), new NullLogger(), 'https://criticalmaps.example');

        self::assertSame([], $client->cityTraces($this->city(), new \DateTime('2026-01-01'), new \DateTime('2026-12-31')));
        self::assertCount(1, $client->cityTraces($this->city(), new \DateTime('2026-01-01'), new \DateTime('2026-12-31')));
    }
}
