<?php declare(strict_types=1);

namespace Tests\Criticalmass\StaticMap;

use App\Criticalmass\StaticMap\StaticMapImageRegistry;
use App\Criticalmass\StaticMap\StaticMapUrlGenerator;
use Doctrine\DBAL\Connection;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Transaktions-isoliert. */
class StaticMapUrlGeneratorTest extends KernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = static::getContainer()->get(Connection::class);
        $this->connection->beginTransaction();
        $this->connection->executeStatement('DELETE FROM static_map_image');
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();

        parent::tearDown();
    }

    private const string IMAGE = 'https://maps.jetzt/maps/0123456789abcdef0123456789abcdef.webp';

    public function testPolylineAsksOnceAndRemembersTheUrl(): void
    {
        $requests = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests) {
            $requests[] = [$method, $url, $options];

            return new MockResponse(json_encode(['url' => self::IMAGE]));
        });

        $generator = $this->generator($client);

        $first = $generator->forPolyline('abc', '#112233');
        $second = $generator->forPolyline('abc', '#112233');

        self::assertSame(self::IMAGE, $first);
        self::assertSame($first, $second);
        self::assertCount(1, $requests);

        [$method, $url, $options] = $requests[0];
        self::assertSame('POST', $method);
        self::assertSame('https://maps.jetzt/api/static-map', $url);
        self::assertContains('Authorization: Bearer geheim', $options['headers']);

        $body = json_decode($options['body'], true);
        self::assertSame('webp', $body['format']);
        self::assertSame(['type' => 'polyline', 'data' => 'abc', 'color' => '#112233', 'strokeWidth' => 4], $body['elements'][0]);
    }

    public function testInvalidColorFallsBackToRideColor(): void
    {
        $body = null;
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$body) {
            $body = json_decode($options['body'], true);

            return new MockResponse(json_encode(['url' => self::IMAGE]));
        });

        $this->generator($client)->forPolyline('abc', 'rgb(1, 2, 3)');

        self::assertSame(StaticMapUrlGenerator::RIDE_COLOR, $body['elements'][0]['color']);
    }

    public function testMarker(): void
    {
        $body = null;
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$body) {
            $body = json_decode($options['body'], true);

            return new MockResponse(json_encode(['url' => self::IMAGE]));
        });

        self::assertSame(self::IMAGE, $this->generator($client)->forMarker(48.796871234, 9.20515, 'building', '#2e7bb4'));
        self::assertSame(['type' => 'marker', 'lat' => 48.796871, 'lon' => 9.20515, 'icon' => 'building', 'color' => '#2e7bb4'], $body['elements'][0]);
    }

    public function testNothingToDrawAsksNobody(): void
    {
        $client = new MockHttpClient(fn () => throw new \LogicException('darf nicht fragen'));
        $generator = $this->generator($client);

        self::assertNull($generator->forPolyline(null));
        self::assertNull($generator->forPolyline(''));
        self::assertNull($generator->forMarker(null, 9.2));
        self::assertNull($generator->forMarker(0.0, 0.0));
    }

    public function testWithoutTokenNoRequestIsMade(): void
    {
        $client = new MockHttpClient(fn () => throw new \LogicException('darf nicht fragen'));

        self::assertNull($this->generator($client, '')->forPolyline('abc'));
    }

    public function testFailureGivesNullAndIsRememberedBriefly(): void
    {
        $calls = 0;
        $client = new MockHttpClient(function () use (&$calls) {
            ++$calls;

            return new MockResponse('{"error":"kaputt"}', ['http_code' => 500]);
        });

        $generator = $this->generator($client);

        self::assertNull($generator->forPolyline('abc'));
        self::assertNull($generator->forPolyline('abc'));
        self::assertSame(1, $calls);
    }

    public function testUnreachableServiceGivesNull(): void
    {
        $client = new MockHttpClient(new MockResponse('', ['error' => 'Zeitueberschreitung']));

        self::assertNull($this->generator($client)->forPolyline('abc'));
    }

    public function testNonHttpsUrlIsRejected(): void
    {
        $client = new MockHttpClient(new MockResponse(json_encode(['url' => 'http://maps.jetzt/maps/x.webp'])));

        self::assertNull($this->generator($client)->forPolyline('abc'));
    }

    public function testRemovingDeletesTheImageAndKeepsItFromBeingOrderedAgain(): void
    {
        $requests = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests) {
            $requests[] = $method . ' ' . $url;

            if ('DELETE' === $method) {
                self::assertContains('Authorization: Bearer geheim', $options['headers']);

                return new MockResponse('', ['http_code' => 204]);
            }

            return new MockResponse(json_encode(['url' => self::IMAGE]));
        });

        $generator = $this->generator($client);
        $generator->forPolyline('abc', '#112233');

        $generator->withdrawPolyline('abc', '#112233');
        self::assertNull($generator->forPolyline('abc', '#112233'));
        self::assertSame(1, $generator->removeWithdrawn());
        self::assertNull($generator->forPolyline('abc', '#112233'));
        self::assertSame(0, $generator->removeWithdrawn());

        $generator->allowPolyline('abc', '#112233');
        self::assertSame(self::IMAGE, $generator->forPolyline('abc', '#112233'));

        self::assertSame([
            'POST https://maps.jetzt/api/static-map',
            'DELETE https://maps.jetzt/api/maps/0123456789abcdef0123456789abcdef.webp',
            'POST https://maps.jetzt/api/static-map',
        ], $requests);
    }

    public function testTheImagesInEveryFormerColorAreRemoved(): void
    {
        $deleted = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$deleted) {
            if ('DELETE' === $method) {
                $deleted[] = basename($url);

                return new MockResponse('', ['http_code' => 204]);
            }

            $color = ltrim(json_decode($options['body'], true)['elements'][0]['color'], '#');

            return new MockResponse(json_encode(['url' => 'https://maps.jetzt/maps/' . $color . '.webp']));
        });

        $generator = $this->generator($client);
        $generator->forPolyline('abc', '#112233');
        $generator->forPolyline('abc', '#445566');
        $generator->forPolyline('xyz', '#112233');

        $generator->withdrawPolyline('abc', '#445566');
        self::assertSame(2, $generator->removeWithdrawn());

        sort($deleted);
        self::assertSame(['112233.webp', '445566.webp'], $deleted);
        self::assertNull($generator->forPolyline('abc', '#112233'));
        self::assertNotNull($generator->forPolyline('xyz', '#112233'));
    }

    public function testAnImageThatWasNeverNotedIsAskedForAndRemoved(): void
    {
        $client = new MockHttpClient([new MockResponse(json_encode(['url' => self::IMAGE])), new MockResponse('', ['http_code' => 404])]);
        $generator = $this->generator($client);

        $generator->withdrawPolyline('abc');
        self::assertSame(1, $generator->removeWithdrawn());
        self::assertSame(2, $client->getRequestsCount());
    }

    public function testAFailedRemovalIsRepeatedLater(): void
    {
        $status = 500;
        $client = new MockHttpClient(function (string $method) use (&$status) {
            return 'DELETE' === $method ? new MockResponse('', ['http_code' => $status]) : new MockResponse(json_encode(['url' => self::IMAGE]));
        });

        $generator = $this->generator($client);
        $generator->withdrawPolyline('abc');

        self::assertSame(0, $generator->removeWithdrawn());
        self::assertSame(0, $generator->removeWithdrawn(microtime(true) - 1));
        self::assertSame(1, $this->registry()->countWithdrawn());

        $status = 204;
        self::assertSame(1, $generator->removeWithdrawn());
        self::assertSame(0, $this->registry()->countWithdrawn());
    }

    public function testAnUnavailableServiceIsNotAskedForEveryImage(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['http_code' => 503]));
        $generator = $this->generator($client);

        foreach (range(1, 10) as $number) {
            $generator->withdrawPolyline('route' . $number);
        }

        self::assertSame(0, $generator->removeWithdrawn());
        self::assertSame(3, $client->getRequestsCount());
        self::assertSame(10, $this->registry()->countWithdrawn());
    }

    public function testRemovingWithoutTokenAsksNobody(): void
    {
        $client = new MockHttpClient(fn () => throw new \LogicException('darf nicht fragen'));
        $generator = $this->generator($client, '');

        $generator->withdrawPolyline('abc');
        self::assertSame(0, $generator->removeWithdrawn());
        self::assertSame(0, $this->registry()->countWithdrawn());
    }

    private function registry(): StaticMapImageRegistry
    {
        return new StaticMapImageRegistry($this->connection);
    }

    private function generator(MockHttpClient $client, string $token = 'geheim', ArrayAdapter $cache = new ArrayAdapter()): StaticMapUrlGenerator
    {
        return new StaticMapUrlGenerator($client, $cache, new NullLogger(), 'https://maps.jetzt/', $token, $this->registry());
    }
}
