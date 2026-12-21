<?php declare(strict_types=1);

namespace App\Criticalmass\Imagine\DataLoader;

use App\Criticalmass\Imagine\DataLoader\AccessPolicy\ImageAccessPolicyInterface;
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
 */
final class GuardedImageLoader implements LoaderInterface
{
    public function __construct(
        private readonly LoaderInterface $inner,
        private readonly ImageAccessPolicyInterface $policy,
    ) {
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

        return $this->inner->find($name);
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
