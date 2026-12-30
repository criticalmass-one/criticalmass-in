<?php declare(strict_types=1);

namespace Tests\EventSubscriber;

use App\Criticalmass\Router\ObjectRouterInterface;
use App\Entity\BlockedCity;
use App\Entity\City;
use App\Entity\Ride;
use App\EventSubscriber\SitemapEventSubscriber;
use Doctrine\ORM\EntityManagerInterface;
use Presta\SitemapBundle\Event\SitemapPopulateEvent;
use Presta\SitemapBundle\Service\UrlContainerInterface;
use Presta\SitemapBundle\Sitemap\Url\UrlConcrete;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Tests\Support\SitemapDataTrait;

/**
 * Die Sitemap baut ihre Adressen aus schlanken Zeilen statt ueber den
 * ObjectRouter. Hier der Beleg, dass beide Wege fuer jede Stadt und jede Tour
 * dieselbe Adresse ergeben. Transaktions-isoliert.
 */
final class SitemapUrlEquivalenceTest extends KernelTestCase
{
    use SitemapDataTrait;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em()->getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $connection = $this->em()->getConnection();

        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        }

        parent::tearDown();
    }

    protected function em(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }

    /** @return array{city: list<string>, ride: list<string>} */
    private function sitemapLocs(): array
    {
        $locs = ['city' => [], 'ride' => []];

        $urlContainer = $this->createMock(UrlContainerInterface::class);
        $urlContainer->method('addUrl')->willReturnCallback(function (UrlConcrete $url, string $section) use (&$locs): void {
            $locs[$section][] = $url->getLoc();
        });

        $container = static::getContainer();
        $subscriber = $container->get(SitemapEventSubscriber::class);
        $subscriber->populate(new SitemapPopulateEvent($urlContainer, $container->get('router')));

        return ['city' => $locs['city'], 'ride' => $locs['ride']];
    }

    /** @return array{city: list<string>, ride: list<string>} */
    private function objectRouterLocs(): array
    {
        /** @var ObjectRouterInterface $objectRouter */
        $objectRouter = static::getContainer()->get(ObjectRouterInterface::class);
        $this->em()->clear();

        $blocked = [];
        foreach ($this->em()->getRepository(BlockedCity::class)->findAll() as $block) {
            $blocked[$block->getCity()?->getId()] = true;
        }

        $listed = static fn (City $city): bool => $city->isEnabled() && null !== $city->getMainSlug() && !isset($blocked[$city->getId()]);

        $locs = ['city' => [], 'ride' => []];

        foreach ($this->em()->getRepository(City::class)->findAll() as $city) {
            if ($listed($city)) {
                $locs['city'][] = $objectRouter->generate($city, null, [], UrlGeneratorInterface::ABSOLUTE_URL);
            }
        }

        foreach ($this->em()->getRepository(Ride::class)->findAll() as $ride) {
            if ($ride->isEnabled() && null !== $ride->getCity() && $listed($ride->getCity())) {
                $locs['ride'][] = $objectRouter->generate($ride, null, [], UrlGeneratorInterface::ABSOLUTE_URL);
            }
        }

        // Zwei Touren ohne Slug am selben UTC-Tag teilen sich eine Adresse.
        return ['city' => $locs['city'], 'ride' => array_values(array_unique($locs['ride']))];
    }

    public function testBothWaysProduceTheSameAddresses(): void
    {
        $hamburg = $this->em()->getRepository(City::class)->findOneBy(['city' => 'Hamburg']);
        self::assertInstanceOf(City::class, $hamburg);

        $newYork = $this->createSitemapCity('New York', 'new york');
        $unset = $this->createSitemapCity('Ohne Angabe', 'ohne-angabe');
        $disabled = $this->createSitemapCity('Abgeschaltet', 'abgeschaltet', false);
        $blocked = $this->createSitemapCity('Gesperrt', 'gesperrt');

        $this->createSitemapRide($hamburg, '2031-03-28 23:30:00');
        $this->createSitemapRide($hamburg, '2031-03-29 00:00:00');
        $this->createSitemapRide($hamburg, '2031-04-25 10:00:00');
        $this->createSitemapRide($hamburg, '2031-04-25 17:00:00');
        $this->createSitemapRide($hamburg, '2031-05-30 17:00:00', 'sternfahrt-2031');
        $this->createSitemapRide($hamburg, '2031-05-30 18:00:00', 'kidical mass & mehr');
        $this->createSitemapRide($hamburg, '2031-06-27 17:00:00', null, false);
        $this->createSitemapRide($newYork, '2031-12-26 00:00:00');
        $this->createSitemapRide($unset, '2031-01-31 18:00:00');
        $this->createSitemapRide($disabled, '2031-01-31 18:00:00');
        $this->createSitemapRide($blocked, '2031-01-31 18:00:00');

        $this->setCityEnabledToNull($unset);
        $this->blockSitemapCity($blocked);

        $expected = $this->objectRouterLocs();
        $actual = $this->sitemapLocs();

        self::assertEqualsCanonicalizing($expected['city'], $actual['city']);
        self::assertEqualsCanonicalizing($expected['ride'], $actual['ride']);

        // Damit der Vergleich nicht zwei leere Mengen fuer gleich haelt.
        foreach ([
            'http://localhost/hamburg',
            'http://localhost/new%20york',
            'http://localhost/ohne-angabe',
        ] as $loc) {
            self::assertContains($loc, $actual['city']);
        }

        foreach ([
            'http://localhost/hamburg/2031-03-28',
            'http://localhost/hamburg/2031-03-29',
            'http://localhost/hamburg/2031-04-25',
            'http://localhost/hamburg/sternfahrt-2031',
            'http://localhost/hamburg/kidical%20mass%20%26%20mehr',
            'http://localhost/new%20york/2031-12-26',
            'http://localhost/ohne-angabe/2031-01-31',
        ] as $loc) {
            self::assertContains($loc, $actual['ride']);
        }

        self::assertSame(1, \count(array_keys($actual['ride'], 'http://localhost/hamburg/2031-04-25', true)));

        foreach (['abgeschaltet', 'gesperrt', '2031-06-27'] as $missing) {
            self::assertStringNotContainsString($missing, implode("\n", [...$actual['city'], ...$actual['ride']]));
        }
    }
}
