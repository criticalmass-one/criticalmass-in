<?php declare(strict_types=1);

namespace Tests\Criticalmass\Imagine\Rendition;

use App\Criticalmass\Imagine\Rendition\GuardedFilterService;
use App\Criticalmass\Imagine\Rendition\RenditionGate;
use Imagine\Exception\RuntimeException as ImagineRuntimeException;
use Liip\ImagineBundle\Exception\Binary\Loader\NotLoadableException;
use Liip\ImagineBundle\Service\FilterService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * Fund G2: Eine gescheiterte Fassung wurde bei jedem Aufruf der anonymen
 * Resolve-Route neu berechnet, und gleichzeitige Erstaufrufe rechneten
 * dasselbe Bild mehrfach.
 */
final class RenditionGateTest extends TestCase
{
    private function gate(?ArrayAdapter $failures = null, ?LockFactory $locks = null): RenditionGate
    {
        return new RenditionGate($failures ?? new ArrayAdapter(), $locks ?? new LockFactory(new InMemoryStore()), new NullLogger());
    }

    /**
     * @return callable(): string
     */
    private static function failing(\Throwable $exception): callable
    {
        return static function () use ($exception): string {
            throw $exception;
        };
    }

    private static function thrownBy(callable $call): ?\Throwable
    {
        try {
            $call();
        } catch (\Throwable $exception) {
            return $exception;
        }

        return null;
    }

    public function testAFailedRenditionIsNotComputedAgain(): void
    {
        $gate = $this->gate();
        $calls = 0;
        $bomb = static function () use (&$calls): string {
            ++$calls;

            return self::failing(new ImagineRuntimeException('Unable to open image', 0, new \RuntimeException('cache resources exhausted')))();
        };

        self::assertInstanceOf(ImagineRuntimeException::class, self::thrownBy(static fn () => $gate->render('gallery_photo_large', 'bomb.gif', $bomb)));

        for ($i = 0; $i < 10; ++$i) {
            self::assertInstanceOf(
                NotLoadableException::class,
                self::thrownBy(static fn () => $gate->render('gallery_photo_large', 'bomb.gif', $bomb)),
                'Ein gemerkter Fehlschlag muss "nicht ladbar" melden.',
            );
        }

        self::assertSame(1, $calls);
        self::assertFalse($gate->hasFailed('gallery_photo_thumb', 'bomb.gif'), 'Andere Filter sind eigene Eintraege.');
    }

    public function testInfrastructureErrorsAreNotRemembered(): void
    {
        $gate = $this->gate();

        try {
            $gate->render('thumb', 'photo.jpg', self::failing(new \LogicException('Datenbank weg')));
        } catch (\LogicException) {
        }

        self::assertFalse($gate->hasFailed('thumb', 'photo.jpg'));
    }

    public function testAForcedRenderRetriesAndClearsTheFailure(): void
    {
        $gate = $this->gate();

        try {
            $gate->render('thumb', 'photo.jpg', self::failing(new NotLoadableException('kaputt')));
        } catch (NotLoadableException) {
        }

        self::assertTrue($gate->hasFailed('thumb', 'photo.jpg'));
        self::assertSame('ok', $gate->render('thumb', 'photo.jpg', static fn (): string => 'ok', true));
        self::assertFalse($gate->hasFailed('thumb', 'photo.jpg'));
    }

    public function testRenderingHoldsALockPerFilterAndPath(): void
    {
        $locks = new LockFactory(new InMemoryStore());
        $gate = $this->gate(locks: $locks);

        $heldDuringRender = null;
        $otherFree = null;

        $gate->render('thumb', 'photo.jpg', function () use ($locks, &$heldDuringRender, &$otherFree): string {
            $probe = $locks->createLock('rendition-' . hash('xxh128', "thumb\0photo.jpg"));
            $heldDuringRender = !$probe->acquire(false);

            $other = $locks->createLock('rendition-' . hash('xxh128', "thumb\0other.jpg"));
            $otherFree = $other->acquire(false);
            $other->release();

            return 'ok';
        });

        self::assertTrue($heldDuringRender, 'Ein zweiter Aufruf derselben Fassung muss warten.');
        self::assertTrue($otherFree, 'Andere Fassungen rechnen parallel.');

        $after = $locks->createLock('rendition-' . hash('xxh128', "thumb\0photo.jpg"));
        self::assertTrue($after->acquire(false), 'Nach dem Rechnen ist die Sperre frei.');
    }

    public function testTheFilterServiceGoesThroughTheGate(): void
    {
        $inner = $this->createMock(FilterService::class);
        $inner->expects(self::once())
            ->method('getUrlOfFilteredImage')
            ->willThrowException(new NotLoadableException('Bildbombe'));

        $service = new GuardedFilterService($inner, $this->gate());

        for ($i = 0; $i < 3; ++$i) {
            try {
                $service->getUrlOfFilteredImage('bomb.png', 'gallery_photo_large');
                self::fail();
            } catch (NotLoadableException) {
            }
        }
    }

    public function testBustingTheCacheForgetsTheFailure(): void
    {
        $gate = $this->gate();
        $inner = $this->createMock(FilterService::class);
        $inner->method('getUrlOfFilteredImage')->willReturnOnConsecutiveCalls(
            self::throwException(new NotLoadableException('kaputt')),
            '/media/cache/thumb/photo.jpg',
        );
        $inner->method('bustCache')->willReturn(true);

        $service = new GuardedFilterService($inner, $gate);

        try {
            $service->getUrlOfFilteredImage('photo.jpg', 'thumb');
        } catch (NotLoadableException) {
        }

        $service->bustCache('photo.jpg', 'thumb');
        self::assertSame('/media/cache/thumb/photo.jpg', $service->getUrlOfFilteredImage('photo.jpg', 'thumb'));
    }
}
