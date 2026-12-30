<?php declare(strict_types=1);

namespace Tests\Criticalmass\Sitemap;

use App\Criticalmass\Sitemap\SitemapGenerator;
use PHPUnit\Framework\TestCase;
use Presta\SitemapBundle\Event\SitemapPopulateEvent;
use Presta\SitemapBundle\Sitemap\Url\GoogleImageUrlDecorator;
use Presta\SitemapBundle\Sitemap\Url\Url;
use Presta\SitemapBundle\Sitemap\Url\UrlConcrete;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Der Index nennt je Abschnitt das juengste Aenderungsdatum der Eintraege,
 * nicht den Zeitpunkt des Aufbaus.
 */
final class SitemapGeneratorTest extends TestCase
{
    private const string NS = 'http://www.sitemaps.org/schemas/sitemap/0.9';

    /**
     * @param list<array{0: Url, 1: string}> $entries
     *
     * @return array<string, ?string> Adresse des Abschnitts => lastmod im Index
     */
    private function indexLastmods(array $entries, ?int $itemsBySet = null): array
    {
        $routes = new RouteCollection();
        $routes->add('PrestaSitemapBundle_section', new Route('/sitemap.{name}.{_format}'));

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(SitemapPopulateEvent::class, static function (SitemapPopulateEvent $event) use ($entries): void {
            foreach ($entries as [$url, $section]) {
                $event->getUrlContainer()->addUrl($url, $section);
            }
        });

        $generator = new SitemapGenerator($dispatcher, new UrlGenerator($routes, RequestContext::fromUri('https://criticalmass.in')), $itemsBySet);

        $document = new \DOMDocument();
        self::assertTrue($document->loadXML($generator->fetchAll()[SitemapGenerator::ROOT]->toXml()));

        $lastmods = [];

        foreach ($document->getElementsByTagNameNS(self::NS, 'sitemap') as $sitemap) {
            $loc = $sitemap->getElementsByTagNameNS(self::NS, 'loc')->item(0)?->textContent;
            $lastmods[(string) $loc] = $sitemap->getElementsByTagNameNS(self::NS, 'lastmod')->item(0)?->textContent;
        }

        return $lastmods;
    }

    private static function url(string $path, ?string $lastmod = null): UrlConcrete
    {
        return new UrlConcrete(
            'https://criticalmass.in' . $path,
            null === $lastmod ? null : new \DateTimeImmutable($lastmod, new \DateTimeZone('UTC'))
        );
    }

    public function testTheIndexCarriesTheNewestLastmodOfEachSection(): void
    {
        $lastmods = $this->indexLastmods([
            [self::url('/'), 'pages'],
            [self::url('/hamburg', '2026-05-01 10:00:00'), 'city'],
            [self::url('/berlin', '2026-11-03 08:15:00'), 'city'],
            [self::url('/bremen'), 'city'],
            [self::url('/kiel', '2025-01-01 00:00:00'), 'city'],
        ]);

        self::assertSame([
            'https://criticalmass.in/sitemap.pages.xml' => null,
            'https://criticalmass.in/sitemap.city.xml' => '2026-11-03T08:15:00+00:00',
        ], $lastmods);
    }

    public function testTwoBuildsOfUnchangedDataGiveTheSameIndex(): void
    {
        $entries = [[self::url('/hamburg', '2026-05-01 10:00:00'), 'city'], [self::url('/'), 'pages']];

        $first = $this->indexLastmods($entries);
        usleep(1_100_000);

        self::assertSame($first, $this->indexLastmods($entries));
    }

    public function testOverflowSectionsCarryTheirOwnNewestLastmod(): void
    {
        $lastmods = $this->indexLastmods([
            [self::url('/hamburg/1', '2026-01-01 00:00:00'), 'ride'],
            [self::url('/hamburg/2', '2026-03-01 00:00:00'), 'ride'],
            [self::url('/hamburg/3', '2026-02-01 00:00:00'), 'ride'],
            [self::url('/hamburg/4'), 'ride'],
            [self::url('/hamburg/5'), 'ride'],
        ], 2);

        self::assertSame([
            'https://criticalmass.in/sitemap.ride.xml' => '2026-03-01T00:00:00+00:00',
            'https://criticalmass.in/sitemap.ride_0.xml' => '2026-02-01T00:00:00+00:00',
            'https://criticalmass.in/sitemap.ride_1.xml' => null,
        ], $lastmods);
    }

    public function testDecoratedEntriesCount(): void
    {
        $lastmods = $this->indexLastmods([
            [new GoogleImageUrlDecorator(self::url('/hamburg', '2026-05-01 10:00:00')), 'city'],
        ]);

        self::assertSame(['https://criticalmass.in/sitemap.city.xml' => '2026-05-01T10:00:00+00:00'], $lastmods);
    }
}
