<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Entity\City;
use App\Entity\Promotion;
use App\Entity\Region;
use App\Entity\Ride;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Die Karten der Entdecken-, Regions- und Promotionsseite holen ihre Daten
 * ausserhalb von /api, und nur das, was sie zeichnen.
 */
final class PageMapDataTest extends AbstractControllerTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get('doctrine')->getManager();
        $this->em->getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->rollBack();

        parent::tearDown();
    }

    private function hamburg(): City
    {
        $city = $this->em->getRepository(City::class)->findOneBy(['city' => 'Hamburg']);
        self::assertInstanceOf(City::class, $city);

        return $city;
    }

    /** @return list<array<string, mixed>> */
    private function load(string $url): array
    {
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex');

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    private function promotion(string $query, bool $showMap = true): void
    {
        $this->em->persist((new Promotion())
            ->setSlug('kartenprobe')
            ->setTitle('Kartenprobe')
            ->setQuery($query)
            ->setShowMap($showMap)
            ->setCreatedAt(new \DateTime())
            ->setUpdatedAt(new \DateTime()));
        $this->em->flush();
    }

    private function ride(?float $latitude, ?float $longitude): Ride
    {
        $ride = (new Ride())
            ->setCity($this->hamburg())
            ->setTitle('Kartenprobe')
            ->setLocation('Moorweide')
            ->setDateTime(new \DateTime('2031-07-04 22:30:00', new \DateTimeZone('UTC')))
            ->setCreatedAt(new \DateTime())
            ->setUpdatedAt(new \DateTime())
            ->setEnabled(true);
        $ride->setLatitude($latitude)->setLongitude($longitude);
        $this->em->persist($ride);
        $this->em->flush();

        return $ride;
    }

    public function testCitiesWithoutPlaceOrDisabledAreMissing(): void
    {
        $before = count($this->load('/map/cities'));

        $this->hamburg()->setLatitude(0.0)->setLongitude(0.0);
        $this->em->flush();
        self::assertCount($before - 1, $this->load('/map/cities'));

        $this->hamburg()->setEnabled(false)->setLatitude(53.5)->setLongitude(10.0);
        $this->em->flush();
        self::assertCount($before - 1, $this->load('/map/cities'));
    }

    public function testQueryParametersChangeNothing(): void
    {
        self::assertSame($this->load('/map/cities'), $this->load('/map/cities?size=1&extended=true&regionSlug=hamburg'));
        self::assertSame($this->load('/map/regions/hamburg'), $this->load('/map/regions/hamburg?size=1&regionSlug=germany'));
    }

    public function testRegionMapHoldsPositionsOfAllLevelsBelow(): void
    {
        $crawler = $this->client->request('GET', '/world/europe/germany');
        self::assertResponseIsSuccessful();
        self::assertSame('/map/regions/germany', $crawler->filter('#region-map')->attr('data-map--query-map-data-url-value'));

        $hamburg = ['latitude' => $this->hamburg()->getLatitude(), 'longitude' => $this->hamburg()->getLongitude()];

        foreach (['hamburg', 'germany', 'europe', 'world'] as $slug) {
            self::assertContains($hamburg, $this->load('/map/regions/' . $slug), $slug);
        }

        self::assertNotContains($hamburg, $this->load('/map/regions/bayern'));
    }

    public function testPromotionMapShowsTheRidesOfThePage(): void
    {
        $this->ride(53.56, 9.98);
        $this->promotion('year=2031&month=7&size=50');

        $crawler = $this->client->request('GET', '/promotion/kartenprobe');
        self::assertResponseIsSuccessful();
        self::assertSame('/map/promotions/kartenprobe', $crawler->filter('#promotion-map')->attr('data-map--query-map-data-url-value'));

        // 22:30 UTC ist in Hamburg schon der naechste Tag.
        self::assertSame([[
            'title' => 'Kartenprobe',
            'date' => '05.07.2031',
            'time' => '00:30',
            'location' => 'Moorweide',
            'latitude' => 53.56,
            'longitude' => 9.98,
            'url' => $crawler->filter('#ride-table tbody tr td:nth-child(4) a')->attr('href'),
        ]], $this->load('/map/promotions/kartenprobe?year=2030&size=1'));
    }

    public function testRideWithoutPlaceIsDrawnInTheCityCentre(): void
    {
        $this->ride(0.0, 0.0);
        $this->promotion('year=2031&month=7&size=50');

        $markers = $this->load('/map/promotions/kartenprobe');

        self::assertCount(1, $markers);
        self::assertSame($this->hamburg()->getLatitude(), $markers[0]['latitude']);
    }

    public function testPromotionWithoutMapHasNoMapData(): void
    {
        $this->promotion('year=2031&month=7', false);

        $this->client->request('GET', '/map/promotions/kartenprobe');
        self::assertResponseStatusCodeSame(404);
    }

    #[DataProvider('unknownAddresses')]
    public function testUnknownAddressIsNotFound(string $url): void
    {
        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(404);
    }

    /** @return iterable<string, array{string}> */
    public static function unknownAddresses(): iterable
    {
        yield 'Region' => ['/map/regions/gibt-es-nicht'];
        yield 'Promotion' => ['/map/promotions/gibt-es-nicht'];
    }

    public function testPagesAndCitiesKeepTheirAddresses(): void
    {
        foreach ([
            '/hamburg' => 'caldera_criticalmass_city_show',
            '/hamburg/cities' => 'caldera_criticalmass_ride_show',
            '/hamburg/regions' => 'caldera_criticalmass_ride_show',
            '/promotion/cities' => 'caldera_criticalmass_promotion_show',
            '/world/europe/regions' => 'caldera_criticalmass_region_world_region_2',
            '/map' => 'caldera_criticalmass_ride_map',
        ] as $path => $route) {
            self::assertSame($route, static::getContainer()->get('router')->match($path)['_route'], $path);
        }
    }

    /**
     * Seiten rufen die API nicht auf: Sie verlangt ein Token, das der Browser nicht hat.
     */
    public function testNoTemplateOrScriptCallsTheApi(): void
    {
        $root = static::getContainer()->getParameter('kernel.project_dir');
        $hits = [];

        foreach (['templates', 'assets', 'public/js'] as $directory) {
            /** @var \SplFileInfo $file */
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
                // Das Captcha-Widget ruft unter diesem Pfad den Captcha-Server auf, nicht unsere API.
                if (in_array($file->getExtension(), ['twig', 'js'], true)
                    && 'captcha-widget.js' !== $file->getFilename()
                    && preg_match('#criticalmass_rest_|["\'`]/api/#', (string) file_get_contents($file->getPathname()))) {
                    $hits[] = $file->getPathname();
                }
            }
        }

        self::assertSame([], $hits);
    }
}
