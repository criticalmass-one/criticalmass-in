<?php declare(strict_types=1);

namespace Tests\Criticalmass\Embed;

use App\Criticalmass\Embed\RenderedImageCache;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class RenderedImageCacheTest extends TestCase
{
    public function testAnImageIsDrawnOnceAndOnlyDrawingIsLimited(): void
    {
        $limiter = new RateLimiterFactory(['id' => 'image', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 hour'], new InMemoryStorage());
        $cache = new RenderedImageCache(new ArrayAdapter(), $limiter);
        $request = Request::create('/', server: ['REMOTE_ADDR' => '192.0.2.1']);
        $drawn = 0;
        $render = static function () use (&$drawn): string {
            return 'Bild ' . ++$drawn;
        };

        $images = [
            $cache->get($request, 'a', $render),
            $cache->get($request, 'a', $render),
            $cache->get(Request::create('/', server: ['REMOTE_ADDR' => '198.51.100.1']), 'b', $render),
        ];
        self::assertSame(['Bild 1', 'Bild 1', 'Bild 2'], $images);

        $this->expectException(TooManyRequestsHttpException::class);
        $cache->get($request, 'c', $render);
    }
}
