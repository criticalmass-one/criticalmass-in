<?php declare(strict_types=1);

namespace App\Criticalmass\PhotoImport\Review;

use App\Criticalmass\Image\Guard\ImageBombGuard;
use App\Criticalmass\Image\Guard\ImagickResourceLimits;
use App\Criticalmass\Image\Guard\UnsafeImageException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Produces small JPEG thumbnails of staged candidate images for the review page.
 *
 * Staged photos live outside the web root and are served owner-only, so they cannot go
 * through the public LiipImagine cache. Thumbnailing is therefore done in-process via
 * ImageMagick (present in production); when it is unavailable (e.g. CI) this returns null
 * and the caller falls back to streaming the original bytes.
 *
 * Security findings G10/F1 (21.12.2026): the preview decoded the full image on every
 * GET and let ImageMagick pick the coder from the magic bytes. Now the bytes must pass
 * ImageBombGuard (raster format, size and frame limits) first, ImageMagick reads them
 * with the detected coder forced, and each thumbnail is computed once and cached under
 * the content-addressed staged filename.
 */
class CandidatePreviewThumbnailer
{
    private const int MAX_SIZE = 320;

    private readonly CacheInterface $cache;

    public function __construct(
        private readonly ImageBombGuard $guard = new ImageBombGuard(),
        #[Autowire(service: 'cache.candidate_preview')]
        ?CacheInterface $cache = null,
    ) {
        $this->cache = $cache ?? new ArrayAdapter();
    }

    /**
     * Thumbnail for a staged file, computed at most once per file.
     *
     * @param callable(): string $loadBytes reads the staged file, only called on a cache miss
     *
     * @return string|null JPEG thumbnail bytes, or null if no thumbnail could be produced
     */
    public function cachedThumbnail(string $stagedFilename, callable $loadBytes): ?string
    {
        $key = 'candidate_preview_' . hash('xxh128', $stagedFilename);

        $thumbnail = $this->cache->get($key, function (ItemInterface $item) use ($loadBytes): string|false {
            return $this->thumbnail($loadBytes()) ?? false;
        });

        return false === $thumbnail ? null : $thumbnail;
    }

    /**
     * @return string|null JPEG thumbnail bytes, or null if no thumbnail could be produced
     */
    public function thumbnail(string $bytes): ?string
    {
        try {
            $inspection = $this->guard->inspect($bytes);
        } catch (UnsafeImageException) {
            return null;
        }

        if (!\extension_loaded('imagick')) {
            return null;
        }

        ImagickResourceLimits::apply();

        $imagick = new \Imagick();

        try {
            // Never let ImageMagick guess the format from the content.
            $imagick->setFormat($inspection->format);

            if ('jpeg' === $inspection->format) {
                // Lets the JPEG decoder scale down while decoding instead of
                // materialising the full-size image.
                $imagick->setOption('jpeg:size', sprintf('%dx%d', self::MAX_SIZE * 2, self::MAX_SIZE * 2));
            }

            // Only the first frame of an animation.
            $imagick->readImageBlob($bytes, $inspection->format . ':preview[0]');
            $imagick->setImageFormat('jpeg');
            $imagick->thumbnailImage(self::MAX_SIZE, self::MAX_SIZE, true);
            $imagick->setImageCompressionQuality(80);
            // A preview needs no metadata — strip it to keep the thumbnail small.
            $imagick->stripImage();

            return $imagick->getImageBlob();
        } catch (\Throwable) {
            return null;
        } finally {
            $imagick->clear();
        }
    }
}
