<?php declare(strict_types=1);

namespace Tests\EventSubscriber;

use App\EventSubscriber\SitemapEventSubscriber;
use App\Repository\CityRepository;
use App\Repository\RideRepository;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Presta\SitemapBundle\Event\SitemapPopulateEvent;
use Presta\SitemapBundle\Service\UrlContainerInterface;
use Presta\SitemapBundle\Sitemap\Url\UrlConcrete;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Routing\Exception\InvalidParameterException;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class SitemapEventSubscriberTest extends TestCase
{
    /** @var list<array{string, UrlConcrete}> */
    private array $added = [];

    private CityRepository&MockObject $cityRepository;
    private RideRepository&MockObject $rideRepository;

    protected function setUp(): void
    {
        $this->added = [];
        $this->cityRepository = $this->createMock(CityRepository::class);
        $this->rideRepository = $this->createMock(RideRepository::class);
    }

    /**
     * Ein echter Generator mit den Routen der Seite, eingestellt wie ausserhalb
     * von dev: Die Anforderungen der Routen werden beim Erzeugen nicht geprueft.
     */
    private function urlGenerator(): UrlGeneratorInterface
    {
        $routes = new RouteCollection();

        foreach (SitemapEventSubscriber::PAGE_ROUTES as $index => $name) {
            $routes->add($name, new Route(0 === $index ? '/' : '/page-' . $index));
        }

        $routes->add('caldera_criticalmass_city_show', new Route('/{citySlug}'));
        $routes->add('caldera_criticalmass_ride_show', new Route('/{citySlug}/{rideIdentifier}', requirements: ['citySlug' => '(?!api$)[^/]+']));

        $generator = new UrlGenerator($routes, RequestContext::fromUri('https://criticalmass.in'));
        $generator->setStrictRequirements(null);

        return $generator;
    }

    private function populate(?string $section = null, ?UrlGeneratorInterface $urlGenerator = null, ?LoggerInterface $logger = null): void
    {
        $urlContainer = $this->createMock(UrlContainerInterface::class);
        $urlContainer->method('addUrl')->willReturnCallback(function (UrlConcrete $url, string $section): void {
            $this->added[] = [$section, $url];
        });

        $subscriber = new SitemapEventSubscriber($this->cityRepository, $this->rideRepository, $logger ?? new NullLogger());
        $subscriber->populate(new SitemapPopulateEvent($urlContainer, $urlGenerator ?? $this->urlGenerator(), $section));
    }

    /** @return list<string> */
    private function locs(string $section): array
    {
        $locs = [];

        foreach ($this->added as [$addedSection, $url]) {
            if ($addedSection === $section) {
                $locs[] = $url->getLoc();
            }
        }

        return $locs;
    }

    /** @return array{citySlug: ?string, rideSlug: ?string, dateTime: \DateTime, lastmod: ?\DateTime} */
    private static function ride(?string $citySlug, ?string $rideSlug, string $dateTime, ?string $lastmod = null): array
    {
        $utc = new \DateTimeZone('UTC');

        return [
            'citySlug' => $citySlug,
            'rideSlug' => $rideSlug,
            'dateTime' => new \DateTime($dateTime, $utc),
            'lastmod' => null === $lastmod ? null : new \DateTime($lastmod, $utc),
        ];
    }

    #[Test]
    public function subscribesToSitemapPopulateEvent(): void
    {
        self::assertSame([SitemapPopulateEvent::class => 'populate'], SitemapEventSubscriber::getSubscribedEvents());
    }

    #[Test]
    public function fillsPagesCitiesAndRidesWithAbsoluteUrls(): void
    {
        $this->cityRepository->method('findSitemapRows')->willReturn([
            ['citySlug' => 'hamburg', 'lastmod' => new \DateTime('2026-05-01 10:00:00', new \DateTimeZone('UTC'))],
            ['citySlug' => 'new york', 'lastmod' => null],
        ]);
        $this->rideRepository->method('findSitemapRows')->willReturn([
            self::ride('hamburg', null, '2024-05-31 17:00:00', '2024-06-01 08:00:00'),
            self::ride('hamburg', 'kidical-mass', '2024-06-02 13:00:00'),
        ]);

        $this->populate();

        self::assertSame('https://criticalmass.in/', $this->locs('pages')[0]);
        self::assertCount(\count(SitemapEventSubscriber::PAGE_ROUTES), $this->locs('pages'));
        self::assertSame(['https://criticalmass.in/hamburg', 'https://criticalmass.in/new%20york'], $this->locs('city'));
        self::assertSame(['https://criticalmass.in/hamburg/2024-05-31', 'https://criticalmass.in/hamburg/kidical-mass'], $this->locs('ride'));
    }

    #[Test]
    public function entriesCarryTheirOwnLastmodAndNothingElse(): void
    {
        $this->cityRepository->method('findSitemapRows')->willReturn([
            ['citySlug' => 'hamburg', 'lastmod' => new \DateTime('2026-05-01 10:00:00', new \DateTimeZone('UTC'))],
        ]);
        $this->rideRepository->method('findSitemapRows')->willReturn([
            self::ride('hamburg', null, '2024-05-31 17:00:00', '2024-06-01 08:00:00'),
            self::ride('hamburg', 'ohne-datum', '2024-06-02 13:00:00'),
        ]);

        $this->populate();

        $lastmod = [];
        foreach ($this->added as [, $url]) {
            $lastmod[$url->getLoc()] = $url->getLastmod()?->format('c');
            self::assertNull($url->getChangefreq());
            self::assertNull($url->getPriority());
        }

        self::assertNull($lastmod['https://criticalmass.in/']);
        self::assertSame('2026-05-01T10:00:00+00:00', $lastmod['https://criticalmass.in/hamburg']);
        self::assertSame('2024-06-01T08:00:00+00:00', $lastmod['https://criticalmass.in/hamburg/2024-05-31']);
        self::assertNull($lastmod['https://criticalmass.in/hamburg/ohne-datum']);
    }

    #[Test]
    public function theRideAddressUsesTheUtcDay(): void
    {
        $this->rideRepository->method('findSitemapRows')->willReturn([
            self::ride('new york', null, '2026-12-26 00:00:00'),
            self::ride('hamburg', null, '2026-12-25 23:30:00'),
        ]);

        $this->populate(SitemapEventSubscriber::SECTION_RIDE);

        self::assertSame(['https://criticalmass.in/new%20york/2026-12-26', 'https://criticalmass.in/hamburg/2026-12-25'], $this->locs('ride'));
    }

    #[Test]
    public function aRequestedSectionLeavesTheOthersAlone(): void
    {
        $this->cityRepository->expects(self::once())->method('findSitemapRows')->willReturn([['citySlug' => 'hamburg', 'lastmod' => null]]);
        $this->rideRepository->expects(self::never())->method('findSitemapRows');

        $this->populate(SitemapEventSubscriber::SECTION_CITY);

        self::assertSame(['city'], array_unique(array_column($this->added, 0)));
    }

    #[Test]
    public function anUnknownSectionAddsNothing(): void
    {
        $this->cityRepository->expects(self::never())->method('findSitemapRows');
        $this->rideRepository->expects(self::never())->method('findSitemapRows');

        $this->populate('foo');

        self::assertSame([], $this->added);
    }

    #[Test]
    public function twoRidesOnTheSameAddressAreListedOnce(): void
    {
        $this->rideRepository->method('findSitemapRows')->willReturn([
            self::ride('hamburg', null, '2024-05-31 10:00:00', '2024-01-01 00:00:00'),
            self::ride('hamburg', null, '2024-05-31 17:00:00', '2024-02-02 00:00:00'),
            self::ride('berlin', null, '2024-05-31 17:00:00'),
        ]);

        $this->populate(SitemapEventSubscriber::SECTION_RIDE);

        self::assertSame(['https://criticalmass.in/hamburg/2024-05-31', 'https://criticalmass.in/berlin/2024-05-31'], $this->locs('ride'));
        self::assertSame('2024-01-01', $this->added[0][1]->getLastmod()?->format('Y-m-d'));
    }

    /**
     * Ausserhalb von dev prueft der Router beim Erzeugen nichts: Ein leerer Slug
     * ergaebe /hamburg/, einer mit Schraegstrich die Adresse einer anderen Seite.
     */
    #[Test]
    public function rowsWithoutAUsableAddressAreSkippedEvenWithoutStrictRequirements(): void
    {
        $this->cityRepository->method('findSitemapRows')->willReturn([
            ['citySlug' => '', 'lastmod' => null],
            ['citySlug' => null, 'lastmod' => null],
            ['citySlug' => 'a/b', 'lastmod' => null],
            ['citySlug' => 'hamburg', 'lastmod' => null],
        ]);
        $this->rideRepository->method('findSitemapRows')->willReturn([
            self::ride('hamburg', '', '2024-05-31 17:00:00'),
            self::ride('hamburg', '   ', '2024-05-31 17:00:00'),
            self::ride('hamburg', 'sommer/2024', '2024-05-31 17:00:00'),
            self::ride('', 'gut', '2024-05-31 17:00:00'),
            self::ride(null, 'gut', '2024-05-31 17:00:00'),
            self::ride('hamburg', 'gut', '2024-05-31 17:00:00'),
        ]);

        $warnings = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function (string $message, array $context) use (&$warnings): void {
            $warnings[] = $context;
        });

        $this->populate(logger: $logger);

        self::assertSame(['https://criticalmass.in/hamburg'], $this->locs('city'));
        self::assertSame(['https://criticalmass.in/hamburg/gut'], $this->locs('ride'));
        self::assertSame([
            ['count' => 3, 'section' => 'city'],
            ['count' => 5, 'section' => 'ride'],
        ], $warnings);
    }

    /**
     * RideValueResolver streicht Bindestriche am Ende und liest alles in
     * Datumsform als Monat oder Tag: Solche Slugs fuehren nicht zur Tour.
     */
    #[Test]
    public function rideSlugsTheRidePageCannotResolveAreSkipped(): void
    {
        $this->rideRepository->method('findSitemapRows')->willReturn([
            self::ride('hamburg', '2026-07', '2026-07-31 17:00:00'),
            self::ride('hamburg', '2026-7', '2026-07-31 17:00:00'),
            self::ride('hamburg', '2026-12-24', '2026-12-20 17:00:00'),
            self::ride('hamburg', '2026-1224', '2026-12-20 17:00:00'),
            self::ride('hamburg', '2026-12-', '2026-12-20 17:00:00'),
            self::ride('hamburg', 'nacht-', '2026-12-20 17:00:00'),
            self::ride('hamburg', 'nacht-2026', '2026-12-20 17:00:00'),
            self::ride('hamburg', '2026-nacht', '2026-12-20 17:00:00'),
            self::ride('hamburg', '2026', '2026-12-20 17:00:00'),
            self::ride('hamburg', '12345-12', '2026-12-20 17:00:00'),
            self::ride('hamburg', null, '2026-12-21 17:00:00'),
        ]);

        $warnings = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function (string $message, array $context) use (&$warnings): void {
            $warnings[] = $context;
        });

        $this->populate(SitemapEventSubscriber::SECTION_RIDE, logger: $logger);

        self::assertSame([
            'https://criticalmass.in/hamburg/nacht-2026',
            'https://criticalmass.in/hamburg/2026-nacht',
            'https://criticalmass.in/hamburg/2026',
            'https://criticalmass.in/hamburg/12345-12',
            'https://criticalmass.in/hamburg/2026-12-21',
        ], $this->locs('ride'));
        self::assertSame([['count' => 6, 'section' => 'ride']], $warnings);
    }

    #[Test]
    public function rowsTheRouterRejectsOrLeavesEmptyAreSkipped(): void
    {
        $this->rideRepository->method('findSitemapRows')->willReturn([
            self::ride('hamburg', 'abgelehnt', '2024-05-31 17:00:00'),
            self::ride('hamburg', 'leer', '2024-05-31 17:00:00'),
            self::ride('hamburg', 'gut', '2024-05-31 17:00:00'),
        ]);

        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturnCallback(static function (string $name, array $parameters): string {
            return match ($parameters['rideIdentifier']) {
                'abgelehnt' => throw new InvalidParameterException('nope'),
                'leer' => '',
                default => 'https://criticalmass.in/hamburg/' . $parameters['rideIdentifier'],
            };
        });

        $this->populate(SitemapEventSubscriber::SECTION_RIDE, $urlGenerator);

        self::assertSame(['https://criticalmass.in/hamburg/gut'], $this->locs('ride'));
    }
}
