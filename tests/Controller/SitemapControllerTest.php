<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Entity\City;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Tests\Support\SitemapDataTrait;

/**
 * /sitemap.xml und ihre Abschnitte. Transaktions-isoliert; der Speicher der
 * Sitemap lebt im Test je Kernel, deshalb entstehen die Testdaten vor dem
 * ersten Abruf.
 */
final class SitemapControllerTest extends AbstractControllerTestCase
{
    use SitemapDataTrait;

    private const string NS = 'http://www.sitemaps.org/schemas/sitemap/0.9';

    private KernelBrowser $client;

    /** @var array{array<mixed>, array<mixed>} */
    private array $environment;

    protected function setUp(): void
    {
        $this->environment = [$_ENV, $_SERVER];
    }

    protected function tearDown(): void
    {
        if (static::$booted) {
            $connection = $this->em()->getConnection();

            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
        }

        [$_ENV, $_SERVER] = $this->environment;

        parent::tearDown();
    }

    private function boot(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em()->getConnection()->beginTransaction();
    }

    protected function em(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }

    private function hamburg(): City
    {
        $city = $this->em()->getRepository(City::class)->findOneBy(['city' => 'Hamburg']);
        self::assertInstanceOf(City::class, $city);

        return $city;
    }

    private function fetch(string $path, string $host = 'localhost'): \DOMDocument
    {
        $this->client->request('GET', $path, server: ['HTTP_HOST' => $host]);

        self::assertResponseIsSuccessful();

        $document = new \DOMDocument();
        self::assertTrue($document->loadXML((string) $this->client->getResponse()->getContent()), 'Die Antwort ist wohlgeformtes XML.');

        return $document;
    }

    /** @return list<string> */
    private static function locs(\DOMDocument $document): array
    {
        $locs = [];

        foreach ($document->getElementsByTagNameNS(self::NS, 'loc') as $loc) {
            $locs[] = $loc->textContent;
        }

        return $locs;
    }

    public function testTheIndexListsTheThreeSections(): void
    {
        $this->boot();

        $ride = $this->createSitemapRide($this->hamburg(), '2031-05-30 17:00:00', 'sternfahrt-2031');
        $this->setRideColumns($ride, ['updatedat' => '2099-01-02 03:04:05']);

        $document = $this->fetch('/sitemap.xml');

        self::assertSame('sitemapindex', $document->documentElement?->localName);
        self::assertSame(self::NS, $document->documentElement->namespaceURI);
        self::assertSame([
            'http://localhost/sitemap.pages.xml',
            'http://localhost/sitemap.city.xml',
            'http://localhost/sitemap.ride.xml',
        ], self::locs($document));

        // Je Abschnitt das juengste Aenderungsdatum der Eintraege, nicht der
        // Zeitpunkt des Aufbaus; die Uebersichtsseiten tragen keines.
        $lastmods = [];
        foreach ($document->getElementsByTagNameNS(self::NS, 'sitemap') as $sitemap) {
            $lastmods[] = $sitemap->getElementsByTagNameNS(self::NS, 'lastmod')->item(0)?->textContent;
        }

        self::assertNull($lastmods[0]);
        self::assertNotNull($lastmods[1]);
        self::assertLessThan('2099', $lastmods[1]);
        self::assertSame('2099-01-02T03:04:05+00:00', $lastmods[2]);
    }

    /** Die Tourseite liest solche Kennungen als Datum bzw. kann die Tour nicht darstellen. */
    public function testRidesWhoseAddressDoesNotLeadToTheRidePageAreMissing(): void
    {
        $this->boot();

        $city = $this->createSitemapCity('Sitemapstadt', 'sitemapstadt');
        $this->createSitemapRide($city, '2031-07-25 17:00:00', '2031-07');
        $this->createSitemapRide($city, '2031-12-20 17:00:00', '2031-12-24');
        $this->createSitemapRide($city, '2031-08-29 17:00:00', 'nacht-');
        $this->createSitemapRide($city, '2031-09-26 17:00:00', 'sommerfest');
        $withoutDate = $this->createSitemapRide($city, '2031-10-31 17:00:00', 'ohne-datum');
        $this->setRideColumns($withoutDate, ['datetime' => null]);

        $locs = array_values(array_filter(
            self::locs($this->fetch('/sitemap.ride.xml')),
            static fn (string $loc): bool => str_starts_with($loc, 'http://localhost/sitemapstadt/')
        ));

        self::assertSame(['http://localhost/sitemapstadt/sommerfest'], $locs);

        // Gegenprobe an der Seite selbst: Die Kennung in Datumsform fuehrt nicht zur Tour.
        $this->client->request('GET', '/sitemapstadt/2031-12-24');
        self::assertFalse($this->client->getResponse()->isSuccessful());
        $this->client->request('GET', '/sitemapstadt/sommerfest');
        self::assertResponseIsSuccessful();
    }

    public function testResponsesMayBeCachedAndStayOutOfSearchResults(): void
    {
        $this->boot();

        foreach (['/sitemap.xml', '/sitemap.city.xml'] as $path) {
            $this->client->request('GET', $path);

            self::assertResponseIsSuccessful();
            self::assertResponseHeaderSame('Content-Type', 'text/xml; charset=UTF-8');
            self::assertResponseHeaderSame('X-Robots-Tag', 'noindex');

            $cacheControl = (string) $this->client->getResponse()->headers->get('Cache-Control');
            self::assertStringContainsString('public', $cacheControl);
            self::assertStringContainsString('max-age=3600', $cacheControl);
            self::assertStringNotContainsString('private', $cacheControl);
        }
    }

    public function testThePagesSectionListsTheOverviewPages(): void
    {
        $this->boot();

        $document = $this->fetch('/sitemap.pages.xml');

        self::assertSame('urlset', $document->documentElement?->localName);
        self::assertSame(self::NS, $document->documentElement->namespaceURI);
        self::assertSame([
            'http://localhost/',
            'http://localhost/citylist',
            'http://localhost/calendar',
            'http://localhost/map',
            'http://localhost/world',
            'http://localhost/statistic',
        ], self::locs($document));
    }

    /**
     * Was in der Sitemap steht, muss ein Gast auch abrufen und eine Suchmaschine
     * aufnehmen duerfen. Die Kopfzeile X-Robots-Tag laesst sich hier nicht
     * pruefen: Im Debug-Modus setzt Symfony sie auf jede Antwort.
     */
    public function testTheOverviewPagesAreOpenToGuestsWithoutANoindexTag(): void
    {
        $this->boot();

        foreach (self::locs($this->fetch('/sitemap.pages.xml')) as $loc) {
            $path = (string) parse_url($loc, \PHP_URL_PATH);
            $crawler = $this->client->request('GET', $path);

            self::assertResponseIsSuccessful($path);
            self::assertCount(0, $crawler->filter('meta[name="robots"][content*="noindex"]'), $path);
        }
    }

    public function testCitiesAndRidesAreListedWithLastmodAndNothingElse(): void
    {
        $this->boot();

        $city = $this->createSitemapCity('New York', 'new york');
        $ride = $this->createSitemapRide($city, '2031-12-26 00:00:00');
        $this->createSitemapRide($this->hamburg(), '2031-05-30 17:00:00', 'sternfahrt-2031');
        $this->setRideColumns($ride, ['updatedat' => '2031-12-27 09:08:07']);

        $cities = $this->fetch('/sitemap.city.xml');
        $rides = $this->fetch('/sitemap.ride.xml');

        self::assertSame('urlset', $rides->documentElement?->localName);
        self::assertContains('http://localhost/hamburg', self::locs($cities));
        self::assertContains('http://localhost/new%20york', self::locs($cities));
        self::assertContains('http://localhost/new%20york/2031-12-26', self::locs($rides));
        self::assertContains('http://localhost/hamburg/sternfahrt-2031', self::locs($rides));

        $lastmod = null;
        foreach ($rides->getElementsByTagNameNS(self::NS, 'url') as $url) {
            self::assertSame(1, $url->getElementsByTagNameNS(self::NS, 'loc')->length);

            if ('http://localhost/new%20york/2031-12-26' === $url->getElementsByTagNameNS(self::NS, 'loc')->item(0)?->textContent) {
                $lastmod = $url->getElementsByTagNameNS(self::NS, 'lastmod')->item(0)?->textContent;
            }
        }

        self::assertSame('2031-12-27T09:08:07+00:00', $lastmod);

        foreach ([$cities, $rides] as $document) {
            self::assertSame(0, $document->getElementsByTagNameNS(self::NS, 'changefreq')->length);
            self::assertSame(0, $document->getElementsByTagNameNS(self::NS, 'priority')->length);
        }
    }

    /** Jede Fixture-Tour steht unter der Adresse, unter der die Seite sie auch findet. */
    public function testListedRideAddressesResolve(): void
    {
        $this->boot();

        $locs = self::locs($this->fetch('/sitemap.ride.xml'));
        self::assertNotEmpty($locs);

        foreach (\array_slice($locs, 0, 3) as $loc) {
            $this->client->request('GET', (string) parse_url($loc, \PHP_URL_PATH));
            self::assertResponseIsSuccessful($loc);
        }
    }

    public function testDisabledRidesAndHiddenCitiesAreMissing(): void
    {
        $this->boot();

        $this->createSitemapRide($this->hamburg(), '2031-06-27 17:00:00', 'abgesagte-tour', false);
        $disabled = $this->createSitemapCity('Abgeschaltet', 'abgeschaltet', false);
        $this->createSitemapRide($disabled, '2031-01-31 18:00:00');
        $blocked = $this->createSitemapCity('Gesperrt', 'gesperrt');
        $this->createSitemapRide($blocked, '2031-01-31 18:00:00');
        $this->blockSitemapCity($blocked);
        $unset = $this->createSitemapCity('Ohne Angabe', 'ohne-angabe');
        $this->createSitemapRide($unset, '2031-01-31 18:00:00');
        $this->setCityEnabledToNull($unset);

        $cities = self::locs($this->fetch('/sitemap.city.xml'));
        $rides = self::locs($this->fetch('/sitemap.ride.xml'));
        $all = implode("\n", [...$cities, ...$rides]);

        self::assertStringNotContainsString('abgesagte-tour', $all);
        self::assertStringNotContainsString('abgeschaltet', $all);
        self::assertStringNotContainsString('gesperrt', $all);
        self::assertContains('http://localhost/ohne-angabe', $cities);
        self::assertContains('http://localhost/ohne-angabe/2031-01-31', $rides);
    }

    /** @return iterable<string, array{string}> */
    public static function unknownFiles(): iterable
    {
        yield 'unbekannter Abschnitt' => ['/sitemap.foo.xml'];
        yield 'Ueberlauf, den es nicht gibt' => ['/sitemap.ride_9.xml'];
        yield 'zwei Punkte' => ['/sitemap.foo.bar.xml'];
        yield 'Grossbuchstaben' => ['/sitemap.RIDE.xml'];
        yield 'anderes Format' => ['/sitemap.json'];
    }

    #[DataProvider('unknownFiles')]
    public function testUnknownFilesAreNotFound(string $path): void
    {
        $this->boot();

        $this->client->request('GET', $path);

        self::assertResponseStatusCodeSame(404);
    }

    /** Ohne Vorrang faengt /{citySlug} beide Adressen ab. */
    public function testTheSitemapRoutesWinOverTheCityRoute(): void
    {
        $this->boot();

        $router = static::getContainer()->get('router');

        self::assertSame('PrestaSitemapBundle_index', $router->match('/sitemap.xml')['_route']);
        self::assertSame('PrestaSitemapBundle_section', $router->match('/sitemap.ride.xml')['_route']);
        self::assertSame('PrestaSitemapBundle_section', $router->match('/sitemap.ride_0.xml')['_route']);
        self::assertSame('caldera_criticalmass_city_show', $router->match('/sitemap')['_route']);
    }

    public function testAConfiguredBaseUrlReplacesTheRequestHost(): void
    {
        $_ENV['SITEMAP_BASE_URL'] = $_SERVER['SITEMAP_BASE_URL'] = 'https://criticalmass.in';

        $this->boot();

        $locs = [
            ...self::locs($this->fetch('/sitemap.xml', 'criticalmass.one')),
            ...self::locs($this->fetch('/sitemap.pages.xml', 'criticalmass.one')),
            ...self::locs($this->fetch('/sitemap.city.xml', 'criticalmass.one')),
            ...self::locs($this->fetch('/sitemap.ride.xml', 'criticalmass.one')),
        ];

        self::assertContains('https://criticalmass.in/sitemap.ride.xml', $locs);
        self::assertContains('https://criticalmass.in/hamburg', $locs);

        foreach ($locs as $loc) {
            self::assertStringStartsWith('https://criticalmass.in/', $loc);
        }

        // Der Tausch gilt nur fuer den Aufbau: Die Seite selbst bleibt beim Host der Anfrage.
        $this->client->request('GET', '/hamburg', server: ['HTTP_HOST' => 'criticalmass.one']);
        self::assertStringContainsString('criticalmass.one/hamburg', (string) $this->client->getResponse()->getContent());
    }
}
