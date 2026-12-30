<?php declare(strict_types=1);

namespace Tests\EventListener;

use App\Criticalmass\CriticalMaps\CriticalMapsTraceClient;
use App\Criticalmass\RouteOverlay\CityRouteOverlayProvider;
use App\Criticalmass\Router\ObjectRouterInterface;
use App\Entity\Ride;
use App\Entity\Track;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

final class RouteOverlayCacheInvalidatorTest extends KernelTestCase
{
    private int $cityId;

    /**
     * Eine andere Anfrage legt zwischen Flush und COMMIT noch einmal den alten Stand ab.
     */
    public function testAnEntryStoredBeforeTheCommitIsDroppedAfterTheResponse(): void
    {
        self::bootKernel();

        /** @var EntityManagerInterface $manager */
        $manager = self::getContainer()->get('doctrine')->getManager();
        $ride = $manager->getRepository(Ride::class)->findOneBy(['enabled' => true]);
        self::assertInstanceOf(Ride::class, $ride);
        $this->cityId = (int) $ride->getCity()?->getId();

        self::assertSame('alt', $this->overlay('alt'));

        $manager->getConnection()->beginTransaction();

        try {
            $ride->setTitle($ride->getTitle() . ' (neu)');
            $manager->flush();

            self::assertSame('vor dem COMMIT', $this->overlay('vor dem COMMIT'));
        } finally {
            // Die Suite teilt sich die Datenbank; für den Zwischenspeicher zählt nur der Ablauf.
            $manager->getConnection()->rollBack();
        }

        self::getContainer()->get('event_dispatcher')->dispatch(new TerminateEvent(self::$kernel, new Request(), new Response()), KernelEvents::TERMINATE);

        self::assertSame('neu', $this->overlay('neu'));
    }

    /**
     * Eine Berechnung liest die Tracks, dann wird einer ausgeblendet, und erst danach
     * legt sie ihr Ergebnis ab.
     */
    public function testLinesComputedBeforeAChangeAreNotShownAfterIt(): void
    {
        self::bootKernel();

        /** @var EntityManagerInterface $manager */
        $manager = self::getContainer()->get('doctrine')->getManager();
        $track = $manager->createQuery('SELECT t FROM ' . Track::class . ' t JOIN t.ride r JOIN t.trackPolylines p WHERE t.enabled = true AND t.deleted = false AND r.enabled = true AND r.city IS NOT NULL')
            ->setMaxResults(1)->getOneOrNullResult();
        self::assertInstanceOf(Track::class, $track);
        $ride = $track->getRide();
        $city = $ride?->getCity();
        self::assertNotNull($city);
        $manager->getConnection()->beginTransaction();

        $change = static function () use ($manager, $ride): void {
            $manager->createQuery('UPDATE ' . Track::class . ' t SET t.enabled = false WHERE t.ride = :ride')->execute(['ride' => $ride]);
            $ride->setTitle($ride->getTitle() . ' (neu)');
            $manager->flush();
        };
        $router = $this->createStub(ObjectRouterInterface::class);
        $router->method('generate')->willReturnCallback(static function () use (&$change): string {
            // Mitten in der Berechnung: Die Tracks sind schon geladen.
            if (null !== $change) {
                [$run, $change] = [$change, null];
                $run();
            }

            return '/tour';
        });

        $provider = new CityRouteOverlayProvider(
            $manager,
            self::getContainer()->get(CriticalMapsTraceClient::class),
            $router,
            self::getContainer()->get('cache.route_overlay'),
        );

        try {
            $rideIds = static fn (array $lines): array => array_column($lines, 'rideId');

            self::assertContains($ride->getId(), $rideIds($provider->lines($city, null, [CityRouteOverlayProvider::SOURCE_TRACKS])));
            self::assertNotContains($ride->getId(), $rideIds($provider->lines($city, null, [CityRouteOverlayProvider::SOURCE_TRACKS])));
        } finally {
            $manager->getConnection()->rollBack();
            self::getContainer()->get('cache.route_overlay')->invalidateTags([CityRouteOverlayProvider::cacheTag((int) $city->getId())]);
        }
    }

    private function overlay(string $value): string
    {
        /** @var TagAwareCacheInterface $cache */
        $cache = self::getContainer()->get('cache.route_overlay');

        return $cache->get('overlay_invalidator_test', function (ItemInterface $item) use ($value): string {
            $item->tag(CityRouteOverlayProvider::cacheTag($this->cityId));

            return $value;
        });
    }
}
