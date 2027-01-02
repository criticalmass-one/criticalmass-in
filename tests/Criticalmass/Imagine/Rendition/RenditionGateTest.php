<?php declare(strict_types=1);

namespace Tests\Criticalmass\Imagine\Rendition;

use App\Criticalmass\Imagine\DataLoader\ImageRejectedException;
use App\Criticalmass\Imagine\Rendition\GuardedFilterService;
use App\Criticalmass\Imagine\Rendition\RenditionBusyException;
use App\Criticalmass\Imagine\Rendition\RenditionGate;
use App\Criticalmass\Imagine\Rendition\VisitorRenditionGuard;
use Imagine\Exception\RuntimeException as ImagineRuntimeException;
use Liip\ImagineBundle\Exception\Binary\Loader\NotLoadableException;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Liip\ImagineBundle\Service\FilterService;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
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
    private function gate(?ArrayAdapter $failures = null, ?LockFactory $locks = null, ?LoggerInterface $logger = null, float $wait = RenditionGate::WAIT_SECONDS): RenditionGate
    {
        return new RenditionGate($failures ?? new ArrayAdapter(), $locks ?? new LockFactory(new InMemoryStore()), $logger ?? new NullLogger(), RenditionGate::MAX_PARALLEL_RENDERS, $wait);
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
            $gate->render('thumb', 'photo.jpg', self::failing(new ImageRejectedException('kaputt')));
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
            ->willThrowException(new ImageRejectedException('Bildbombe'));

        $service = new GuardedFilterService($inner, $this->gate(), $this->createStub(CacheManager::class), $this->createStub(VisitorRenditionGuard::class));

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
            self::throwException(new ImageRejectedException('kaputt')),
            '/media/cache/thumb/photo.jpg',
        );
        $inner->method('bustCache')->willReturn(true);

        $service = new GuardedFilterService($inner, $gate, $this->createStub(CacheManager::class), $this->createStub(VisitorRenditionGuard::class));

        try {
            $service->getUrlOfFilteredImage('photo.jpg', 'thumb');
        } catch (NotLoadableException) {
        }

        $service->bustCache('photo.jpg', 'thumb');
        self::assertSame('/media/cache/thumb/photo.jpg', $service->getUrlOfFilteredImage('photo.jpg', 'thumb'));
    }

    /**
     * Einwand zu #1674: Die Zugriffsregel (verborgenes Foto, Zufallspfad) und ein
     * fehlendes Original werfen dieselbe NotLoadableException. Gemerkt, bekam ein
     * wieder eingeblendetes Foto einen Tag lang keine Fassung, und jeder
     * Zufallspfad legte eine Datei im Pool an und schrieb eine Warnung.
     */
    public function testARefusalByTheAccessPolicyIsNotRemembered(): void
    {
        $failures = new ArrayAdapter();
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->messages[] = (string) $message;
            }
        };
        $gate = $this->gate($failures, logger: $logger);

        foreach (['verborgen.jpg', 'gibt-es-nicht-' . bin2hex(random_bytes(4)) . '.jpg'] as $path) {
            try {
                $gate->render('gallery_photo_large', $path, self::failing(new NotLoadableException(sprintf('Source image "%s" is not available.', $path))));
            } catch (NotLoadableException) {
            }

            self::assertFalse($gate->hasFailed('gallery_photo_large', $path));
        }

        self::assertSame([], array_filter($failures->getValues(), static fn ($value): bool => null !== $value), 'Abgelehnte Pfade duerfen den Pool nicht fuellen.');
        self::assertSame([], $logger->messages);

        // Wieder eingeblendet: Die Fassung entsteht sofort.
        self::assertSame('ok', $gate->render('gallery_photo_large', 'verborgen.jpg', static fn (): string => 'ok'));
    }

    public function testARejectedImageIsRemembered(): void
    {
        $gate = $this->gate();

        try {
            $gate->render('thumb', 'bomb.png', self::failing(new ImageRejectedException('zu gross')));
        } catch (NotLoadableException) {
        }

        self::assertTrue($gate->hasFailed('thumb', 'bomb.png'));
    }

    /**
     * Einwand zu #1674: Verschiedene Fassungen rechneten unbegrenzt parallel.
     */
    public function testOnlyALimitedNumberOfRenditionsAreComputedAtOnce(): void
    {
        $locks = new LockFactory(new InMemoryStore());
        $held = [];

        for ($slot = 0; $slot < RenditionGate::MAX_PARALLEL_RENDERS; ++$slot) {
            $held[] = $lock = $locks->createLock('rendition-slot-' . $slot);
            self::assertTrue($lock->acquire(false));
        }

        $gate = $this->gate(locks: $locks, wait: 0.2);
        $called = false;

        $exception = self::thrownBy(static function () use ($gate, &$called): void {
            $gate->render('thumb', 'photo.jpg', static function () use (&$called): string {
                $called = true;

                return 'ok';
            });
        });

        self::assertInstanceOf(RenditionBusyException::class, $exception);
        self::assertSame(503, $exception->getStatusCode());
        self::assertArrayHasKey('Retry-After', $exception->getHeaders());
        self::assertFalse($called);
        self::assertFalse($gate->hasFailed('thumb', 'photo.jpg'), 'Volle Plaetze sind kein Bildfehler.');

        $held[0]->release();
        self::assertSame('ok', $gate->render('thumb', 'photo.jpg', static fn (): string => 'ok'));

        $probe = $locks->createLock('rendition-slot-0');
        self::assertTrue($probe->acquire(false), 'Nach dem Rechnen ist der Platz wieder frei.');
    }

    public function testWaitingForTheSameRenditionIsBounded(): void
    {
        $locks = new LockFactory(new InMemoryStore());
        $other = $locks->createLock('rendition-' . hash('xxh128', "thumb\0photo.jpg"));
        self::assertTrue($other->acquire(false));

        $gate = $this->gate(locks: $locks, wait: 0.2);
        $started = microtime(true);

        self::assertInstanceOf(RenditionBusyException::class, self::thrownBy(static fn () => $gate->render('thumb', 'photo.jpg', static fn (): string => 'ok')));
        self::assertLessThan(2.0, microtime(true) - $started);
    }

    public function testARequestIsTurnedAwayAtOnceWhenTooManyAreWaiting(): void
    {
        $locks = new LockFactory(new InMemoryStore());
        $held = [$other = $locks->createLock('rendition-' . hash('xxh128', "thumb\0photo.jpg"))];
        $other->acquire(false);

        for ($seat = 0; $seat < RenditionGate::MAX_WAITING; ++$seat) {
            $held[] = $lock = $locks->createLock('rendition-wait-' . $seat);
            $lock->acquire(false);
        }

        $gate = $this->gate(locks: $locks);
        $started = microtime(true);

        self::assertInstanceOf(RenditionBusyException::class, self::thrownBy(static fn () => $gate->render('thumb', 'photo.jpg', static fn (): string => 'ok')));
        self::assertLessThan(1.0, microtime(true) - $started);

        // Wer nicht warten muss, braucht keinen Warteplatz.
        self::assertSame('ok', $gate->render('thumb', 'other.jpg', static fn (): string => 'ok'));

        foreach ($held as $lock) {
            $lock->release();
        }
    }

    public function testTheWaitingSeatIsGivenBack(): void
    {
        $locks = new LockFactory(new InMemoryStore());
        $other = $locks->createLock('rendition-' . hash('xxh128', "thumb\0photo.jpg"));
        $other->acquire(false);

        self::thrownBy(fn () => $this->gate(locks: $locks, wait: 0.1)->render('thumb', 'photo.jpg', static fn (): string => 'ok'));

        self::assertTrue($locks->createLock('rendition-wait-0')->acquire(false));
    }

    public function testARenditionFinishedMeanwhileNeedsNoSlot(): void
    {
        $locks = new LockFactory(new InMemoryStore());
        $held = [];

        for ($slot = 0; $slot < RenditionGate::MAX_PARALLEL_RENDERS; ++$slot) {
            $held[] = $lock = $locks->createLock('rendition-slot-' . $slot);
            self::assertTrue($lock->acquire(false));
        }

        self::assertSame('ok', $this->gate(locks: $locks, wait: 0.1)->render('thumb', 'photo.jpg', static fn (): string => 'ok', isStored: static fn (): bool => true));
    }

    public function testOneClientNetworkCannotTakeAllPlaces(): void
    {
        self::assertLessThan(RenditionGate::MAX_PARALLEL_RENDERS + RenditionGate::MAX_WAITING, RenditionGate::MAX_PER_CLIENT);

        $locks = new LockFactory(new InMemoryStore());
        $gate = $this->gate(locks: $locks);
        $held = [];

        for ($place = 0; $place < RenditionGate::MAX_PER_CLIENT; ++$place) {
            $held[] = $lock = $locks->createLock('rendition-client-' . hash('xxh128', '192.0.2.1') . '-' . $place);
            $lock->acquire(false);
        }

        $render = static fn (): string => 'ok';

        self::assertInstanceOf(RenditionBusyException::class, self::thrownBy(static fn () => $gate->render('thumb', 'photo.jpg', $render, client: '192.0.2.1')));
        self::assertSame('ok', $gate->render('thumb', 'photo.jpg', $render, client: '192.0.2.2'));
        self::assertSame('ok', $gate->render('thumb', 'photo.jpg', $render), 'Hintergrundarbeit zaehlt fuer kein Client-Netz.');

        $held[0]->release();

        for ($i = 0; $i < 3; ++$i) {
            self::assertSame('ok', $gate->render('thumb', 'photo.jpg', $render, client: '192.0.2.1'), 'Der Platz wird nach dem Rechnen frei.');
        }
    }

    public function testARenderSlotStaysFreeForOtherNetworks(): void
    {
        self::assertLessThan(RenditionGate::MAX_PARALLEL_RENDERS, RenditionGate::MAX_RENDERS_PER_CLIENT);

        $locks = new LockFactory(new InMemoryStore());
        $gate = $this->gate(locks: $locks, wait: 0.1);
        $results = [];

        // Verschachtelt statt nebenlaeufig: Jede Fassung rechnet noch, wenn die naechste anfragt.
        $nested = function (int $depth) use (&$nested, &$results, $gate): string {
            if ($depth < RenditionGate::MAX_RENDERS_PER_CLIENT) {
                return $gate->render('thumb', 'photo-' . $depth . '.jpg', static fn (): string => $nested($depth + 1), client: '192.0.2.1');
            }

            $render = static fn (): string => 'ok';
            $results['same'] = self::thrownBy(static fn () => $gate->render('thumb', 'one-more.jpg', $render, client: '192.0.2.1'));
            $results['other'] = $gate->render('thumb', 'other.jpg', $render, client: '192.0.2.2');

            return 'ok';
        };

        self::assertSame('ok', $nested(0));
        self::assertInstanceOf(RenditionBusyException::class, $results['same']);
        self::assertSame('ok', $results['other']);
        self::assertSame('ok', $gate->render('thumb', 'one-more.jpg', static fn (): string => 'ok', client: '192.0.2.1'), 'Danach ist der Anteil wieder frei.');
    }

    /** Private Fassungen zaehlen fuer Konto und Netz: Ein Konto bekommt ueber mehrere Netze nicht mehr Plaetze. */
    public function testARequestCountsForEachOfItsClients(): void
    {
        $locks = new LockFactory(new InMemoryStore());
        $gate = $this->gate(locks: $locks, wait: 0.1);
        $results = [];

        $nested = function (int $depth) use (&$nested, &$results, $gate): string {
            if ($depth < RenditionGate::MAX_RENDERS_PER_CLIENT) {
                return $gate->render('thumb', 'photo-' . $depth . '.jpg', static fn (): string => $nested($depth + 1), client: ['192.0.2.' . $depth, 'user-1']);
            }

            $render = static fn (): string => 'ok';
            $results['same account'] = self::thrownBy(static fn () => $gate->render('thumb', 'one-more.jpg', $render, client: ['192.0.2.9', 'user-1']));
            $results['other account'] = $gate->render('thumb', 'other.jpg', $render, client: ['192.0.2.0', 'user-2']);

            return 'ok';
        };

        self::assertSame('ok', $nested(0));
        self::assertInstanceOf(RenditionBusyException::class, $results['same account']);
        self::assertSame('ok', $results['other account']);
        self::assertSame('ok', $gate->render('thumb', 'one-more.jpg', static fn (): string => 'ok', client: ['192.0.2.9', 'user-1']), 'Danach ist jeder Platz wieder frei.');
    }
}
