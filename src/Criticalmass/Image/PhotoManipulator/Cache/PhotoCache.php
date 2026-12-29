<?php declare(strict_types=1);

namespace App\Criticalmass\Image\PhotoManipulator\Cache;

use App\Criticalmass\Image\PhotoManipulator\PhotoInterface\ManipulateablePhotoInterface;
use App\Entity\Photo;
use Liip\ImagineBundle\Imagine\Cache\Helper\PathHelper;

class PhotoCache extends AbstractPhotoCache
{
    // Only warm the filters that actually load from the photo filesystem.
    // The former `city_image_wide` call used the city loader, so a photo path
    // was never found there and LiipImagine turned that into a 404 — which
    // broke the rotate/censor action even though the image had already been
    // written (#1438).
    private const array PHOTO_FILTERS = ['gallery_photo_thumb', 'gallery_photo_standard', 'gallery_photo_large'];

    public function recachePhoto(ManipulateablePhotoInterface $photo): PhotoCacheInterface
    {
        $path = $this->photoPath($photo);

        if ('' === $path) {
            return $this;
        }

        $this->clearCachedPath($path);

        if ($photo instanceof Photo) {
            // Private Fassungen (ausserhalb von public/) zeigen den Stand vor
            // dem Drehen oder Zensieren. Blieben sie liegen, holte das naechste
            // Wieder-Einblenden das unzensierte Bild zurueck nach
            // public/media/cache (F17). Das Original ist eben geschrieben
            // worden, keine von ihnen ist also die letzte Kopie.
            $this->hiddenPhotoCache?->discardPrivateRenditions($photo);

            if (!$photo->isPubliclyVisible()) {
                // Ein nicht oeffentliches Foto bekommt keine Fassung unter
                // public/media/cache — nginx lieferte sie jedem aus. Die
                // private Bildroute berechnet sie bei Bedarf neu (F16).
                return $this;
            }
        }

        // Erzwungen neu berechnen statt nur Fehlendes zu ergaenzen: Ein
        // Resolve-Aufruf, der die Datei noch vor dem Ueberschreiben gelesen
        // hat, kann seine Fassung des unbearbeiteten Bildes nach dem Loeschen
        // oben ablegen. Ohne `forced` hielte Liip diese Fassung fuer gueltig
        // und liesse sie dauerhaft unter media/cache liegen (F2).
        foreach (self::PHOTO_FILTERS as $filter) {
            try {
                $this->filterService->warmUpCache(PathHelper::urlPathToFilePath($path), $filter, null, true);
            } catch (\Throwable) {
                // Warming the cache is best-effort: a failing filter must never
                // turn a successful manipulation into an error response. The
                // derivative is regenerated lazily on the next request.
            }
        }

        return $this;
    }

    public function clearImageCache(ManipulateablePhotoInterface $photo): PhotoCacheInterface
    {
        return $this->clearCachedPath($this->photoPath($photo));
    }

    public function clearCachedPath(string $path): PhotoCacheInterface
    {
        // Einen leeren Pfad filtert Liip heraus und loescht dann die
        // Verzeichnisse aller Filter vollstaendig. Der Liip-Cache ist fuer
        // rund 1.000 Fotos die einzige erhaltene Kopie — also nie ohne Pfad.
        if ('' === trim($path, '/')) {
            return $this;
        }

        // Ohne Filterliste entfernt Liip die Fassungen dieses Pfades in allen Filtern.
        $this->cacheManager->remove($path);

        return $this;
    }

    public function removeStaleRenditions(string $path): PhotoCacheInterface
    {
        if ('' === trim($path, '/')) {
            return $this;
        }

        try {
            $this->cacheManager->remove($path);
        } catch (\Throwable) {
            // Liip bricht beim ersten Fehler ab; die Fassungen der uebrigen
            // Filter laegen dann weiter oeffentlich unter media/cache.
            foreach (self::PHOTO_FILTERS as $filter) {
                try {
                    $this->cacheManager->remove($path, $filter);
                } catch (\Throwable) {
                    // Was sich nicht loeschen laesst, wird unten verschoben.
                }
            }
        }

        // Auch ohne Fehler: Was jetzt noch liegt, gehoert nicht mehr dorthin.
        $this->hiddenPhotoCache?->concealStaleName(basename($path));

        return $this;
    }

    public function clearPrivateRenditions(string $path): PhotoCacheInterface
    {
        $this->hiddenPhotoCache?->discardPrivateRenditionsOfName(basename($path));

        return $this;
    }

    private function photoPath(ManipulateablePhotoInterface $photo): string
    {
        return (string) $this->uploaderHelper->asset($photo, 'imageFile');
    }
}
