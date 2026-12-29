<?php declare(strict_types=1);

namespace App\EventSubscriber;

use App\Repository\CityRepository;
use App\Repository\RideRepository;
use Presta\SitemapBundle\Event\SitemapPopulateEvent;
use Presta\SitemapBundle\Service\UrlContainerInterface;
use Presta\SitemapBundle\Sitemap\Url\UrlConcrete;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Fuellt die Sitemap: Uebersichtsseiten, sichtbare Staedte, aktive Touren.
 *
 * Staedte und Touren kommen als schlanke Zeilen aus der Datenbank, nicht als
 * Entitaeten; die Adressen entstehen nach derselben Regel wie im ObjectRouter
 * (Hauptslug der Stadt, Slug oder UTC-Tag der Tour).
 */
class SitemapEventSubscriber implements EventSubscriberInterface
{
    public const string SECTION_PAGES = 'pages';
    public const string SECTION_CITY = 'city';
    public const string SECTION_RIDE = 'ride';

    /** Oeffentliche Uebersichtsseiten ohne Parameter. */
    public const array PAGE_ROUTES = [
        'caldera_criticalmass_frontpage',
        'caldera_criticalmass_city_list',
        'caldera_criticalmass_calendar',
        'caldera_criticalmass_ride_map',
        'caldera_criticalmass_region_world',
        'caldera_criticalmass_statistic_overview',
    ];

    public function __construct(
        private readonly CityRepository $cityRepository,
        private readonly RideRepository $rideRepository,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            SitemapPopulateEvent::class => 'populate',
        ];
    }

    public function populate(SitemapPopulateEvent $event): void
    {
        $section = $event->getSection();
        $urlContainer = $event->getUrlContainer();
        $urlGenerator = $event->getUrlGenerator();

        if (null === $section || self::SECTION_PAGES === $section) {
            $this->registerPageUrls($urlContainer, $urlGenerator);
        }

        if (null === $section || self::SECTION_CITY === $section) {
            $this->registerCityUrls($urlContainer, $urlGenerator);
        }

        if (null === $section || self::SECTION_RIDE === $section) {
            $this->registerRideUrls($urlContainer, $urlGenerator);
        }
    }

    private function registerPageUrls(UrlContainerInterface $urlContainer, UrlGeneratorInterface $urlGenerator): void
    {
        foreach (self::PAGE_ROUTES as $routeName) {
            $loc = $urlGenerator->generate($routeName, [], UrlGeneratorInterface::ABSOLUTE_URL);

            $urlContainer->addUrl(new UrlConcrete($loc), self::SECTION_PAGES);
        }
    }

    private function registerCityUrls(UrlContainerInterface $urlContainer, UrlGeneratorInterface $urlGenerator): void
    {
        $skipped = 0;

        foreach ($this->cityRepository->findSitemapRows() as $row) {
            $loc = $this->generate($urlGenerator, 'caldera_criticalmass_city_show', [
                'citySlug' => $row['citySlug'],
            ]);

            if (null === $loc) {
                ++$skipped;

                continue;
            }

            $urlContainer->addUrl(new UrlConcrete($loc, $row['lastmod']), self::SECTION_CITY);
        }

        $this->reportSkipped(self::SECTION_CITY, $skipped);
    }

    private function registerRideUrls(UrlContainerInterface $urlContainer, UrlGeneratorInterface $urlGenerator): void
    {
        $skipped = 0;
        $seen = [];

        foreach ($this->rideRepository->findSitemapRows() as $row) {
            // Dieselbe Regel wie RideRouter: Slug, sonst der UTC-Tag.
            $loc = self::isResolvableRideSlug($row['rideSlug'])
                ? $this->generate($urlGenerator, 'caldera_criticalmass_ride_show', [
                    'citySlug' => $row['citySlug'],
                    'rideIdentifier' => $row['rideSlug'] ?? $row['dateTime']->format('Y-m-d'),
                ])
                : null;

            if (null === $loc) {
                ++$skipped;

                continue;
            }

            // Zwei Touren ohne Slug am selben UTC-Tag teilen sich eine Adresse.
            if (isset($seen[$loc])) {
                continue;
            }

            $seen[$loc] = true;

            $urlContainer->addUrl(new UrlConcrete($loc, $row['lastmod']), self::SECTION_RIDE);
        }

        $this->reportSkipped(self::SECTION_RIDE, $skipped);
    }

    /**
     * Ob die Tourseite diesen Slug als Slug liest. RideValueResolver streicht
     * Bindestriche am Ende und deutet alles in Datumsform (JJJJ-MM, JJJJ-MM-TT)
     * als Monat oder Tag; die Adresse fuehrte dann nicht zu dieser Tour.
     */
    private static function isResolvableRideSlug(?string $slug): bool
    {
        if (null === $slug) {
            return true;
        }

        return !str_ends_with($slug, '-')
            && 1 !== preg_match('/^[0-9]{4}-[0-9]{1,2}-?(?:[0-9]{1,2})?$/', $slug);
    }

    /**
     * Baut die Adresse nur aus brauchbaren Pfadteilen. Ausserhalb von dev prueft
     * der Router die Anforderungen der Route beim Erzeugen nicht
     * (strict_requirements: ~) und setzte einen leeren Slug oder einen mit
     * Schraegstrich einfach ein — heraus kaeme die Adresse einer anderen Seite.
     *
     * @param array<string, ?string> $parameters
     */
    private function generate(UrlGeneratorInterface $urlGenerator, string $routeName, array $parameters): ?string
    {
        foreach ($parameters as $value) {
            if (null === $value || '' === trim($value) || str_contains($value, '/')) {
                return null;
            }
        }

        try {
            $loc = $urlGenerator->generate($routeName, $parameters, UrlGeneratorInterface::ABSOLUTE_URL);
        } catch (RoutingException) {
            return null;
        }

        return '' === $loc ? null : $loc;
    }

    /** Nur die Anzahl: Slugs gehoeren nicht ins Log. */
    private function reportSkipped(string $section, int $skipped): void
    {
        if ($skipped > 0) {
            $this->logger->warning('Sitemap: skipped {count} rows without a usable address in section "{section}".', [
                'count' => $skipped,
                'section' => $section,
            ]);
        }
    }
}
