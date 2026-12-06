<?php declare(strict_types=1);

namespace App\Criticalmass\Image\HiddenPhoto;

use App\Entity\Photo;

/**
 * Findet die Bilddatei eines Fotos, das nur noch Administratoren sehen.
 *
 * Gelöschte Fotos verlassen `public/`, damit ihre Adressen nichts mehr ausliefern.
 * Sie liegen dann im selben Aufbau unter dem privaten Verzeichnis
 * (`photos/<name>`, `media/cache/<filter>/<name>`). Bevorzugt wird die
 * 1600-px-Fassung, weil manche Fotos kein Original mehr haben und die Originale
 * für eine Vorschau unnötig groß sind.
 */
class HiddenPhotoFileLocator
{
    private const string PREVIEW_FILTER = 'gallery_photo_standard';

    public function __construct(
        private readonly string $hiddenPhotoDirectory,
        private readonly string $projectDirectory,
    ) {
    }

    public function locate(Photo $photo): ?string
    {
        $imageName = $photo->getImageName();

        if (null === $imageName || '' === $imageName || basename($imageName) !== $imageName) {
            return null;
        }

        $publicDirectory = $this->projectDirectory . '/public';

        $candidates = [
            sprintf('%s/media/cache/%s/%s', $this->hiddenPhotoDirectory, self::PREVIEW_FILTER, $imageName),
            sprintf('%s/photos/%s', $this->hiddenPhotoDirectory, $imageName),
            sprintf('%s/media/cache/%s/%s', $publicDirectory, self::PREVIEW_FILTER, $imageName),
            sprintf('%s/photos/%s', $publicDirectory, $imageName),
        ];

        foreach ($candidates as $candidate) {
            if (is_file($candidate) && is_readable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }
}
