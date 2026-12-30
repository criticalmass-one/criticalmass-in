<?php declare(strict_types=1);

namespace Tests\EventListener;

use App\Criticalmass\RouteOverlay\CityRouteOverlayProvider;
use App\Entity\Ride;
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
