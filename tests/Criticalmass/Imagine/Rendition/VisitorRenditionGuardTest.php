<?php declare(strict_types=1);

namespace Tests\Criticalmass\Imagine\Rendition;

use App\Criticalmass\Imagine\Rendition\GuardedFilterService;
use App\Criticalmass\Imagine\Rendition\RenditionGate;
use App\Criticalmass\Imagine\Rendition\VisitorRenditionGuard;
use App\Entity\Photo;
use App\Entity\User;
use App\Repository\PhotoRepository;
use Liip\ImagineBundle\Exception\Binary\Loader\NotLoadableException;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Liip\ImagineBundle\Service\FilterService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class VisitorRenditionGuardTest extends TestCase
{
    private RequestStack $requestStack;

    protected function setUp(): void
    {
        $this->requestStack = new RequestStack();
    }

    /**
     * @param list<Photo> $photos
     */
    private function guard(int $limit = 100, array $photos = []): VisitorRenditionGuard
    {
        $repository = $this->createStub(PhotoRepository::class);
        $repository->method('findBy')->willReturn($photos);

        return new VisitorRenditionGuard(
            $this->requestStack,
            new RateLimiterFactory(['id' => 'image_rendition', 'policy' => 'fixed_window', 'limit' => $limit, 'interval' => '1 hour'], new InMemoryStorage()),
            $repository,
        );
    }

    private function visitFrom(string $ip): void
    {
        while (null !== $this->requestStack->pop()) {
        }

        $this->requestStack->push(Request::create('/', server: ['REMOTE_ADDR' => $ip]));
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

    public function testFirstRenditionsAreCountedPerClientNetwork(): void
    {
        $guard = $this->guard(2);

        $this->visitFrom('192.0.2.1');
        $guard->assertMayRender('gallery_photo_thumb', 'a.jpg');
        $guard->assertMayRender('gallery_photo_thumb', 'b.jpg');
        $exception = self::thrownBy(static fn () => $guard->assertMayRender('gallery_photo_thumb', 'c.jpg'));

        self::assertInstanceOf(TooManyRequestsHttpException::class, $exception);
        self::assertGreaterThan(0, $exception->getHeaders()['Retry-After']);

        $this->visitFrom('192.0.2.2');
        self::assertNull(self::thrownBy(static fn () => $guard->assertMayRender('gallery_photo_thumb', 'c.jpg')));
    }

    public function testTheClientNetworkIsKnownOnlyForVisitors(): void
    {
        self::assertNull($this->guard()->clientNetwork());

        $this->visitFrom('192.0.2.1');
        self::assertSame('192.0.2.1', $this->guard()->clientNetwork());
    }

    /** @return iterable<string, array{string}> */
    public static function unlinkedFilters(): iterable
    {
        foreach (VisitorRenditionGuard::UNLINKED_FILTERS as $filter) {
            yield $filter => [$filter];
        }
    }

    #[DataProvider('unlinkedFilters')]
    public function testUnlinkedFiltersAreNotRenderedForVisitors(string $filter): void
    {
        $this->visitFrom('192.0.2.1');

        $this->expectException(NotLoadableException::class);
        $this->guard()->assertMayRender($filter, 'a.jpg');
    }

    public function testTheConsoleMayRenderEverything(): void
    {
        $guard = $this->guard(1);

        foreach (['gallery_photo_large', 'gallery_photo_blurred', 'gallery_photo_thumb', 'gallery_photo_thumb'] as $filter) {
            self::assertNull(self::thrownBy(static fn () => $guard->assertMayRender($filter, 'a.jpg')));
        }
    }

    public function testBlurredRenditionsExistOnlyForGalleriesShownBlurred(): void
    {
        $this->visitFrom('192.0.2.1');

        $open = (new Photo())->setUser((new User())->setBlurGalleries(false));
        $blurred = (new Photo())->setUser((new User())->setBlurGalleries(true));

        self::assertNull(self::thrownBy(fn () => $this->guard(photos: [$blurred])->assertMayRender('gallery_photo_blurred', 'a.jpg')));
        self::assertInstanceOf(NotLoadableException::class, self::thrownBy(fn () => $this->guard(photos: [$open])->assertMayRender('gallery_photo_blurred', 'a.jpg')));
        self::assertInstanceOf(NotLoadableException::class, self::thrownBy(fn () => $this->guard()->assertMayRender('gallery_photo_blurred', 'a.jpg')));
    }

    public function testClearRenditionsAreNotRenderedPubliclyWhenGuestsSeeThemBlurred(): void
    {
        $this->visitFrom('192.0.2.1');

        $open = (new Photo())->setUser((new User())->setBlurGalleries(false));
        $blurred = (new Photo())->setUser((new User())->setBlurGalleries(true));

        foreach (['gallery_photo_thumb', 'gallery_photo_standard'] as $filter) {
            self::assertInstanceOf(NotLoadableException::class, self::thrownBy(fn () => $this->guard(photos: [$blurred])->assertMayRender($filter, 'a.jpg')));
            self::assertNull(self::thrownBy(fn () => $this->guard(photos: [$open])->assertMayRender($filter, 'a.jpg')));
        }
    }

    public function testNoOtherStorageCanBeChosen(): void
    {
        $this->visitFrom('192.0.2.1');

        $this->expectException(NotLoadableException::class);
        $this->guard()->assertMayRender('gallery_photo_thumb', 'a.jpg', 'no_cache_web_path');
    }

    /**
     * Fuer rund 1.000 Fotos ist die vorhandene Fassung die einzige Kopie: Sie kommt
     * immer, auch bei leerem Kontingent, belegten Plaetzen und gesperrtem Filter.
     */
    public function testAStoredRenditionIsNeverHeldUp(): void
    {
        $this->visitFrom('192.0.2.1');
        $guard = $this->guard(1);
        $guard->assertMayRender('gallery_photo_thumb', 'other.jpg');

        $locks = new LockFactory(new InMemoryStore());
        $held = [];

        for ($slot = 0; $slot < RenditionGate::MAX_PARALLEL_RENDERS; ++$slot) {
            $held[] = $lock = $locks->createLock('rendition-slot-' . $slot);
            $lock->acquire(false);
        }

        $cacheManager = $this->createStub(CacheManager::class);
        $cacheManager->method('isStored')->willReturnCallback(static fn (string $path): bool => str_ends_with($path, 'stored.jpg'));
        $cacheManager->method('getRuntimePath')->willReturnCallback(static fn (string $path): string => 'rc/hash/' . $path);

        $inner = $this->createStub(FilterService::class);
        $inner->method('getUrlOfFilteredImage')->willReturn('/media/cache/stored.jpg');
        $inner->method('getUrlOfFilteredImageWithRuntimeFilters')->willReturn('/media/cache/rc/hash/stored.jpg');

        $service = new GuardedFilterService($inner, new RenditionGate(new ArrayAdapter(), $locks, new NullLogger(), waitSeconds: 0.1), $cacheManager, $guard);

        for ($i = 0; $i < 5; ++$i) {
            self::assertSame('/media/cache/stored.jpg', $service->getUrlOfFilteredImage('stored.jpg', 'gallery_photo_large'));
            self::assertSame('/media/cache/rc/hash/stored.jpg', $service->getUrlOfFilteredImageWithRuntimeFilters('stored.jpg', 'gallery_photo_large'));
        }

        self::assertInstanceOf(TooManyRequestsHttpException::class, self::thrownBy(static fn () => $service->getUrlOfFilteredImage('missing.jpg', 'gallery_photo_thumb')));
        self::assertCount(RenditionGate::MAX_PARALLEL_RENDERS, $held);
    }

    /**
     * Wer einen gesperrten Filter in eine Seite einbaut, bekaeme dort eine 404. Dann
     * gehoert er aus UNLINKED_FILTERS heraus.
     */
    public function testNoPageLinksAnUnlinkedFilter(): void
    {
        $root = dirname(__DIR__, 4);
        $files = (new Finder())->files()->in([$root . '/templates', $root . '/assets', $root . '/src/Criticalmass/SeoPage'])->name(['*.twig', '*.js', '*.php']);

        self::assertGreaterThan(0, $files->count());

        foreach ($files as $file) {
            foreach (VisitorRenditionGuard::UNLINKED_FILTERS as $filter) {
                self::assertStringNotContainsString($filter, $file->getContents(), $file->getRelativePathname());
            }
        }
    }
}
