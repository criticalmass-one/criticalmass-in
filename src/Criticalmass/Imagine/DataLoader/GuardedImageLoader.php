<?php declare(strict_types=1);

namespace App\Criticalmass\Imagine\DataLoader;

use App\Criticalmass\Image\Guard\ImageBombGuard;
use App\Criticalmass\Image\Guard\UnsafeImageException;
use App\Criticalmass\Imagine\DataLoader\AccessPolicy\ImageAccessPolicyInterface;
use Liip\ImagineBundle\Binary\BinaryInterface;
use Liip\ImagineBundle\Binary\Loader\LoaderInterface;
use Liip\ImagineBundle\Exception\Binary\Loader\NotLoadableException;

/**
 * Laedt fuer die Liip-Filter nur Dateien, die zu einem Datensatz gehoeren.
 *
 * Die Route /media/cache/resolve/{filter}/{path} ist oeffentlich und fuer
 * gewoehnliche Filter nicht signiert. Ohne diese Pruefung rendert Liip jede
 * Datei, die im Speicher des Filters liegt — bei den Fotos also auch die
 * Sicherung des unbearbeiteten Originals (Photo::$backupName), deren
 * Fassungen ein zensiertes Gesicht wieder zeigen.
 *
 * Gefragt wird die Datenbank erst hier, also nur, wenn Liip die Fassung noch
 * nicht im Cache hat; ausgelieferte Cache-Dateien kosten nichts.
 *
 * Ausserdem gibt er nur Bilder heraus, die ImageBombGuard durchlaesst (Fund G2
 * vom 21.12.2026): Eine Bildbombe, die vor den Upload-Grenzen in den Bestand
 * kam, wird so gar nicht erst an ImageMagick gereicht.
 */
final class GuardedImageLoader implements LoaderInterface
{
    public function __construct(
        private readonly LoaderInterface $inner,
        private readonly ImageAccessPolicyInterface $policy,
        private ?ImageBombGuard $guard = null,
    ) {
        // Fuer den Bestand gelten die weiteren Grenzen (ImageLimits::rendering()).
        $this->guard ??= ImageBombGuard::forRendering();
    }

    /**
     * @param string $path
     */
    public function find($path)
    {
        $name = self::normalize((string) $path);

        if (null === $name || !$this->policy->isLoadable($name)) {
            throw new NotLoadableException(sprintf('Source image "%s" is not available.', $path));
        }

        $binary = $this->inner->find($name);

        try {
            $this->guard?->inspect($binary instanceof BinaryInterface ? $binary->getContent() : (string) $binary);
        } catch (UnsafeImageException $exception) {
            throw new ImageRejectedException(sprintf('Source image "%s" exceeds the processing limits: %s', $path, $exception->getMessage()), 0, $exception);
        }

        return $binary;
    }

    /**
     * Liip reicht den Pfad mal mit (PhotoCache, Twig-Filter), mal ohne
     * fuehrenden Schraegstrich (Resolve-Route) weiter. Gespeichert ist nur der
     * Dateiname.
     */
    private static function normalize(string $path): ?string
    {
        $name = ltrim($path, '/');

        if ('' === $name || str_contains($name, "\0")) {
            return null;
        }

        return $name;
    }
}
