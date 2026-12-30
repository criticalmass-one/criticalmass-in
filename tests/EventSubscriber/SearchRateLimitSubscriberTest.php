<?php declare(strict_types=1);

namespace Tests\EventSubscriber;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;

final class SearchRateLimitSubscriberTest extends KernelTestCase
{
    public function testBothSearchesShareOneGenerousBucketPerNetwork(): void
    {
        $kernel = static::bootKernel();
        $limiter = static::getContainer()->get('limiter.site_search')->create('203.0.113.9');
        $limiter->reset();
        $status = static fn (string $uri, string $ip = '203.0.113.9'): int => $kernel->handle(Request::create($uri, server: ['REMOTE_ADDR' => $ip]))->getStatusCode();

        try {
            self::assertSame(200, $status('/boards/search?q=Hamburg'));
            self::assertSame(200, $status('/search/query?query=Hamburg'));
            self::assertTrue($limiter->consume(118)->isAccepted());

            self::assertSame(429, $status('/boards/search?q=Hamburg'));
            self::assertSame(429, $status('/search/query?query=Hamburg'));
            self::assertSame(200, $status('/boards/overview'));
            self::assertSame(200, $status('/boards/search?q=Hamburg', '198.51.100.7'));
        } finally {
            $limiter->reset();
        }
    }
}
