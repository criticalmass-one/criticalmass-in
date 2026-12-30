<?php declare(strict_types=1);

namespace App\Criticalmass\Imagine\DataLoader;

use App\Criticalmass\Image\HiddenPhoto\HiddenPhotoCache;
use Liip\ImagineBundle\Binary\Loader\LoaderInterface;
use Liip\ImagineBundle\Exception\Binary\Loader\NotLoadableException;

/**
 * Quelle der verschwommenen Fassung: das Original oder, wo es fehlt, die groesste
 * vorhandene Fassung. Fuer rund 1.000 Fotos ist die Fassung die einzige Kopie.
 *
 * Nur fuer die verschwommene: In die uebrigen Filter geriete sonst ein zweites
 * Wasserzeichen oder ein Vorschaubild in voller Groesse. Welche Fotos geladen
 * werden duerfen, prueft der GuardedImageLoader davor.
 */
final class PhotoRenditionFallbackLoader implements LoaderInterface
{
    public function __construct(
        private readonly LoaderInterface $inner,
        private readonly HiddenPhotoCache $hiddenPhotoCache,
    ) {
    }

    /**
     * @param string $path
     */
    public function find($path)
    {
        try {
            return $this->inner->find($path);
        } catch (NotLoadableException $exception) {
            $file = $this->hiddenPhotoCache->largestRendition(ltrim((string) $path, '/'));
            $content = null === $file ? false : @file_get_contents($file);

            if (false === $content) {
                throw $exception;
            }

            return $content;
        }
    }
}
