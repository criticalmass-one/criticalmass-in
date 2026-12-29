<?php declare(strict_types=1);

namespace Tests\Criticalmass\Image\PhotoManipulator\Cache;

use App\Criticalmass\Image\HiddenPhoto\HiddenPhotoCache;
use App\Criticalmass\Image\PhotoManipulator\Cache\PhotoCache;
use App\Entity\Photo;
use App\Criticalmass\Image\PhotoManipulator\PhotoInterface\ManipulateablePhotoInterface;
use Liip\ImagineBundle\Exception\Binary\Loader\NotLoadableException;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Liip\ImagineBundle\Service\FilterService;
use PHPUnit\Framework\TestCase;
use Vich\UploaderBundle\Storage\StorageInterface;
use Vich\UploaderBundle\Templating\Helper\UploaderHelper;

/**
 * Regression coverage for #1438: rotating/censoring a photo returned a 404 while
 * the image was already written, because {@see PhotoCache::recachePhoto()} warmed
 * the LiipImagine cache with the `city_image_wide` filter — whose data loader
 * reads from the city filesystem, where a photo file never exists.
 *
 * Dazu F2: Das Aufwaermen muss eine Fassung ueberschreiben, die ein frueher
 * gestarteter Resolve-Aufruf aus dem unbearbeiteten Bild abgelegt hat, und ein
 * leerer Pfad darf nie den ganzen Liip-Cache loeschen.
 */
class PhotoCacheTest extends TestCase
{
    private function createUploaderHelper(?string $uri): UploaderHelper
    {
        $storage = $this->createMock(StorageInterface::class);
        $storage->method('resolveUri')->willReturn($uri);

        return new UploaderHelper($storage);
    }

    public function testRecacheNeverWarmsWithTheCityImageFilter(): void
    {
        $usedFilters = [];

        $filterService = $this->createMock(FilterService::class);
        $filterService->method('warmUpCache')
            ->willReturnCallback(function (string $path, string $filter) use (&$usedFilters): bool {
                $usedFilters[] = $filter;

                return true;
            });

        $photoCache = new PhotoCache(
            $this->createUploaderHelper('/example.jpg'),
            $this->createMock(CacheManager::class),
            $filterService,
        );

        $photoCache->recachePhoto($this->createMock(ManipulateablePhotoInterface::class));

        self::assertNotContains('city_image_wide', $usedFilters, 'A photo must never be warmed with the city filter');
        self::assertSame(['gallery_photo_thumb', 'gallery_photo_standard', 'gallery_photo_large'], $usedFilters);
    }

    public function testRecacheDoesNotBubbleFilterFailures(): void
    {
        $filterService = $this->createMock(FilterService::class);
        $filterService->method('warmUpCache')
            ->willThrowException(new NotLoadableException('Source image could not be found'));

        $photoCache = new PhotoCache(
            $this->createUploaderHelper('/example.jpg'),
            $this->createMock(CacheManager::class),
            $filterService,
        );

        // Warming the cache is best-effort: a failing filter must never turn a
        // successful manipulation into an error response.
        $result = $photoCache->recachePhoto($this->createMock(ManipulateablePhotoInterface::class));

        self::assertSame($photoCache, $result);
    }

    /**
     * Ein Resolve-Aufruf, der die Datei vor dem Ueberschreiben gelesen hat,
     * kann seine Fassung nach dem Loeschen ablegen. Nur ein erzwungenes
     * Neuberechnen ueberschreibt sie; ohne `forced` hielte Liip sie fuer gueltig.
     */
    public function testRecacheClearsFirstAndThenForcesTheRendering(): void
    {
        $events = [];

        $cacheManager = $this->createMock(CacheManager::class);
        $cacheManager->method('remove')->willReturnCallback(function ($paths, $filters = null) use (&$events): void {
            $events[] = 'remove:' . $paths . ':' . ($filters === null ? 'all' : implode(',', (array) $filters));
        });

        $filterService = $this->createMock(FilterService::class);
        $filterService->method('warmUpCache')
            ->willReturnCallback(function (string $path, string $filter, ?string $resolver = null, bool $forced = false) use (&$events): bool {
                $events[] = sprintf('warm:%s:%s:%s', $path, $filter, $forced ? 'forced' : 'lazy');

                return true;
            });

        (new PhotoCache($this->createUploaderHelper('/zensiert.jpg'), $cacheManager, $filterService))
            ->recachePhoto($this->createMock(ManipulateablePhotoInterface::class));

        self::assertSame([
            'remove:/zensiert.jpg:all',
            'warm:/zensiert.jpg:gallery_photo_thumb:forced',
            'warm:/zensiert.jpg:gallery_photo_standard:forced',
            'warm:/zensiert.jpg:gallery_photo_large:forced',
        ], $events);
    }

    public function testClearCachedPathRemovesThatPathInAllFilters(): void
    {
        $cacheManager = $this->createMock(CacheManager::class);
        $cacheManager->expects(self::once())->method('remove')->with('/original.jpg', null);

        (new PhotoCache($this->createUploaderHelper(null), $cacheManager, $this->createMock(FilterService::class)))
            ->clearCachedPath('/original.jpg');
    }

    /**
     * Liip filtert einen leeren Pfad heraus und loescht dann die Verzeichnisse
     * aller Filter — fuer rund 1.000 Fotos ist der Cache die einzige Kopie.
     */
    public function testEmptyPathNeverReachesTheCacheManager(): void
    {
        $cacheManager = $this->createMock(CacheManager::class);
        $cacheManager->expects(self::never())->method('remove');

        $filterService = $this->createMock(FilterService::class);
        $filterService->expects(self::never())->method('warmUpCache');

        $photoCache = new PhotoCache($this->createUploaderHelper(null), $cacheManager, $filterService);

        $photo = $this->createMock(ManipulateablePhotoInterface::class);
        $photoCache->clearImageCache($photo);
        $photoCache->recachePhoto($photo);
        $photoCache->clearCachedPath('');
        $photoCache->clearCachedPath('/');
    }

    /**
     * F16: Ein nicht oeffentliches Foto (z. B. deaktiviert und dann gedreht)
     * darf nach dem Bearbeiten keine Fassung unter public/media/cache bekommen.
     */
    public function testRecacheOfAHiddenPhotoWarmsNothingPublic(): void
    {
        $photo = new Photo();
        $photo->setImageName('hidden.jpg');
        $photo->setEnabled(false);

        $filterService = $this->createMock(FilterService::class);
        $filterService->expects(self::never())->method('warmUpCache');

        $cacheManager = $this->createMock(CacheManager::class);
        $cacheManager->expects(self::once())->method('remove')->with('/hidden.jpg');

        $hiddenPhotoCache = $this->createMock(HiddenPhotoCache::class);
        $hiddenPhotoCache->expects(self::once())->method('discardPrivateRenditions')->with($photo);

        (new PhotoCache($this->createUploaderHelper('/hidden.jpg'), $cacheManager, $filterService, $hiddenPhotoCache))->recachePhoto($photo);
    }

    /**
     * F17: Private Fassungen zeigen den Stand vor dem Zensieren. Blieben sie
     * liegen, holte das naechste Wieder-Einblenden das unzensierte Bild zurueck.
     */
    public function testRecacheOfAPublicPhotoDiscardsOutdatedPrivateRenditions(): void
    {
        $photo = new Photo();
        $photo->setImageName('public.jpg');

        $filterService = $this->createMock(FilterService::class);
        $filterService->expects(self::exactly(3))->method('warmUpCache')->willReturn(true);

        $hiddenPhotoCache = $this->createMock(HiddenPhotoCache::class);
        $hiddenPhotoCache->expects(self::once())->method('discardPrivateRenditions')->with($photo);

        (new PhotoCache($this->createUploaderHelper('/public.jpg'), $this->createMock(CacheManager::class), $filterService, $hiddenPhotoCache))->recachePhoto($photo);
    }

    public function testClearPrivateRenditionsPassesOnlyTheFileName(): void
    {
        $hiddenPhotoCache = $this->createMock(HiddenPhotoCache::class);
        $hiddenPhotoCache->expects(self::once())->method('discardPrivateRenditionsOfName')->with('superseded.jpg');

        $cacheManager = $this->createMock(CacheManager::class);
        $cacheManager->expects(self::never())->method('remove');

        (new PhotoCache($this->createUploaderHelper('/x.jpg'), $cacheManager, $this->createMock(FilterService::class), $hiddenPhotoCache))
            ->clearPrivateRenditions('/photos/superseded.jpg');
    }
}
