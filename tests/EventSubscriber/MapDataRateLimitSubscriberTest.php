<?php declare(strict_types=1);

namespace Tests\EventSubscriber;

use App\EventSubscriber\MapDataRateLimitSubscriber;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class MapDataRateLimitSubscriberTest extends KernelTestCase
{
    private function event(string $route, string $ip = '192.0.2.1', int $type = HttpKernelInterface::MAIN_REQUEST): RequestEvent
    {
        $request = Request::create('/', server: ['REMOTE_ADDR' => $ip]);
        $request->attributes->set('_route', $route);

        return new RequestEvent($this->createStub(HttpKernelInterface::class), $request, $type);
    }

    public function testAllMapsShareOneBucketPerNetwork(): void
    {
        $subscriber = new MapDataRateLimitSubscriber(new RateLimiterFactory(
            ['id' => 'map_data_test', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 minute'],
            new InMemoryStorage(),
        ));

        $subscriber->onKernelRequest($this->event(MapDataRateLimitSubscriber::ROUTES[0], type: HttpKernelInterface::SUB_REQUEST));
        $subscriber->onKernelRequest($this->event('caldera_criticalmass_ride_map'));
        $subscriber->onKernelRequest($this->event(MapDataRateLimitSubscriber::ROUTES[0]));
        $subscriber->onKernelRequest($this->event(MapDataRateLimitSubscriber::ROUTES[0], '198.51.100.1'));
        $subscriber->onKernelRequest($this->event('caldera_criticalmass_ride_map'));

        $this->expectException(TooManyRequestsHttpException::class);
        $subscriber->onKernelRequest($this->event(MapDataRateLimitSubscriber::ROUTES[1]));
    }

    public function testTheListedRoutesExist(): void
    {
        $routes = static::getContainer()->get('router')->getRouteCollection();

        foreach (MapDataRateLimitSubscriber::ROUTES as $name) {
            self::assertNotNull($routes->get($name), $name);
        }
    }

    public function testTheRoutesOfACityAreLimitedToo(): void
    {
        self::assertContains('caldera_criticalmass_city_route_overlay_data', MapDataRateLimitSubscriber::ROUTES);
    }

    public function testTheKernelThrottlesTheMapData(): void
    {
        $kernel = static::bootKernel();
        $limiter = static::getContainer()->get('limiter.map_data')->create('203.0.113.9');
        $limiter->reset();
        $request = static fn (): Request => Request::create('/map/rides/2031-01-01/2031-01-01', server: ['REMOTE_ADDR' => '203.0.113.9']);

        self::assertSame(200, $kernel->handle($request())->getStatusCode());
        $limiter->consume(299);
        self::assertSame(429, $kernel->handle($request())->getStatusCode());
        $limiter->reset();
    }
}
