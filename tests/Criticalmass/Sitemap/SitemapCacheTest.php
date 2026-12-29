<?php declare(strict_types=1);

namespace Tests\Criticalmass\Sitemap;

use App\Criticalmass\Sitemap\SitemapCache;
use App\Criticalmass\Sitemap\SitemapGenerator;
use PHPUnit\Framework\TestCase;
use Presta\SitemapBundle\Event\SitemapPopulateEvent;
use Presta\SitemapBundle\Sitemap\Url\UrlConcrete;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\Loader\ClosureLoader;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\Router;

final class SitemapCacheTest extends TestCase
{
    private ArrayAdapter $pool;
    private Router $router;
    private RequestContext $requestContext;

    /** Wie viele Eintraege der naechste Aufbau im Abschnitt "ride" bekommt. */
    private int $rides = 1;
    private int $builds = 0;
    private bool $failing = false;

    protected function setUp(): void
    {
        $this->pool = new ArrayAdapter();
        $this->rides = 1;
        $this->builds = 0;
        $this->failing = false;

        $this->requestContext = RequestContext::fromUri('http://request-host.test');
        $this->router = new Router(new ClosureLoader(), static function (): RouteCollection {
            $routes = new RouteCollection();
            $routes->add('PrestaSitemapBundle_section', new Route('/sitemap.{name}.{_format}'));
            $routes->add('ride', new Route('/hamburg/{day}'));

            return $routes;
        }, [], $this->requestContext);
    }

    private function cache(string $baseUrl = '', ?int $itemsBySet = null): SitemapCache
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(SitemapPopulateEvent::class, function (SitemapPopulateEvent $event): void {
            ++$this->builds;

            if ($this->failing) {
                throw new \RuntimeException('Datenbank weg');
            }

            for ($day = 1; $day <= $this->rides; ++$day) {
                $loc = $event->getUrlGenerator()->generate('ride', ['day' => $day], UrlGeneratorInterface::ABSOLUTE_URL);
                $event->getUrlContainer()->addUrl(new UrlConcrete($loc), 'ride');
            }
        });

        $generator = new SitemapGenerator($dispatcher, $this->router, $itemsBySet);

        return new SitemapCache($generator, $this->pool, $this->router, $baseUrl, 3600, new NullLogger());
    }

    public function testEverythingIsBuiltOnceAndThenServedFromThePool(): void
    {
        $cache = $this->cache();

        $index = $cache->index();
        $section = $cache->section('ride');

        self::assertStringContainsString('<loc>http://request-host.test/sitemap.ride.xml</loc>', $index);
        self::assertStringContainsString('<loc>http://request-host.test/hamburg/1</loc>', (string) $section);
        self::assertSame($index, $cache->index());
        self::assertSame($section, $cache->section('ride'));
        self::assertSame(1, $this->builds);
    }

    public function testASectionRequestOnAColdPoolBuildsOnce(): void
    {
        self::assertNotNull($this->cache()->section('ride'));
        self::assertSame(1, $this->builds);
    }

    public function testUnknownSectionsAreNotBuilt(): void
    {
        $cache = $this->cache();
        $cache->index();

        self::assertNull($cache->section('foo'));
        self::assertNull($cache->section('ride_7'));
        self::assertSame(1, $this->builds);
        self::assertFalse($this->pool->hasItem('section.foo'));
    }

    public function testEntriesCarryNoDefaults(): void
    {
        $section = (string) $this->cache()->section('ride');

        self::assertStringNotContainsString('<lastmod>', $section);
        self::assertStringNotContainsString('<changefreq>', $section);
        self::assertStringNotContainsString('<priority>', $section);
    }

    public function testALostSectionIsRebuiltExactlyOnce(): void
    {
        $cache = $this->cache();
        $cache->index();
        $this->pool->deleteItem('section.ride');

        self::assertStringContainsString('/hamburg/1', (string) $cache->section('ride'));
        self::assertSame(2, $this->builds);

        self::assertNotNull($cache->section('ride'));
        $cache->index();
        self::assertSame(2, $this->builds);
    }

    /** Der alte Index nennt ride_0 noch, der neue Aufbau braucht den Ueberlauf nicht mehr. */
    public function testASectionThatVanishedWithTheRebuildIsNotFound(): void
    {
        $this->rides = 3;
        $cache = $this->cache(itemsBySet: 2);

        self::assertStringContainsString('sitemap.ride_0.xml', $cache->index());

        $this->rides = 1;
        $this->pool->deleteItem('section.ride_0');

        self::assertNull($cache->section('ride_0'));
        self::assertSame(2, $this->builds);
        self::assertStringNotContainsString('sitemap.ride_0.xml', $cache->index());

        self::assertNull($cache->section('ride_0'));
        self::assertSame(2, $this->builds);
    }

    public function testOverflowSectionsAreListedAndServed(): void
    {
        $this->rides = 5;
        $cache = $this->cache(itemsBySet: 2);

        $index = $cache->index();

        foreach (['ride', 'ride_0', 'ride_1'] as $name) {
            self::assertStringContainsString('/sitemap.' . $name . '.xml</loc>', $index);
        }

        self::assertSame(2, substr_count((string) $cache->section('ride'), '<url>'));
        self::assertSame(2, substr_count((string) $cache->section('ride_0'), '<url>'));
        self::assertSame(1, substr_count((string) $cache->section('ride_1'), '<url>'));
        self::assertNull($cache->section('ride_2'));
        self::assertSame(1, $this->builds);
    }

    public function testTheBaseUrlReplacesTheRequestHostEverywhere(): void
    {
        $cache = $this->cache('https://example.org');

        self::assertStringContainsString('<loc>https://example.org/sitemap.ride.xml</loc>', $cache->index());
        self::assertStringContainsString('<loc>https://example.org/hamburg/1</loc>', (string) $cache->section('ride'));
        self::assertStringNotContainsString('request-host.test', $cache->index() . $cache->section('ride'));
    }

    public function testTheRouterContextIsRestoredAfterTheBuild(): void
    {
        $this->cache('https://example.org')->index();

        self::assertSame($this->requestContext, $this->router->getContext());
        self::assertSame('http://request-host.test/hamburg/9', $this->router->generate('ride', ['day' => 9], UrlGeneratorInterface::ABSOLUTE_URL));
    }

    public function testTheRouterContextIsRestoredAfterAFailedBuild(): void
    {
        $this->failing = true;
        $cache = $this->cache('https://example.org');

        try {
            $cache->index();
            self::fail('Der Aufbau haette scheitern muessen.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Datenbank weg', $exception->getMessage());
        }

        self::assertSame($this->requestContext, $this->router->getContext());
        self::assertFalse($this->pool->hasItem('index'));

        // Ein gescheiterter Aufbau hinterlaesst nichts; der naechste Abruf baut neu.
        $this->failing = false;
        self::assertStringContainsString('https://example.org/sitemap.ride.xml', $cache->index());
    }

    public function testTheIndexExpiresBeforeItsSections(): void
    {
        $this->cache()->index();

        $remaining = fn (string $key): float => $this->expiry($key) - microtime(true);

        self::assertEqualsWithDelta(3600, $remaining('index'), 5);
        self::assertEqualsWithDelta(3900, $remaining('section.ride'), 5);
    }

    private function expiry(string $key): float
    {
        $expiries = (new \ReflectionProperty(ArrayAdapter::class, 'expiries'))->getValue($this->pool);

        return (float) $expiries[$key];
    }
}
