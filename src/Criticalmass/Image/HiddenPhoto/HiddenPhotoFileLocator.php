<?php declare(strict_types=1);

namespace App\Criticalmass\Image\HiddenPhoto;

use App\Entity\Photo;

/**
 * Findet die Bilddateien eines Fotos, das nur noch Administratoren sehen.
 *
 * Gelöschte Fotos verlassen `public/`, damit ihre Adressen nichts mehr ausliefern.
 * Sie liegen dann im selben Aufbau unter dem privaten Verzeichnis
 * (`photos/<name>`, `media/cache/<filter>/<name>`). Für die Ansicht wird die
 * 1600-px-Fassung bevorzugt, für Listen das Vorschaubild — manche Fotos haben
 * kein Original mehr, und die Originale sind dafür unnötig groß.
 */
class HiddenPhotoFileLocator
{
    private const string PREVIEW_FILTER = 'gallery_photo_standard';
    private const string THUMBNAIL_FILTER = 'gallery_photo_thumb';

    public function __construct(
        private readonly string $hiddenPhotoDirectory,
        private readonly string $projectDirectory,
    ) {
    }

    public function locate(Photo $photo, bool $thumbnail = false): ?string
    {
        $imageName = $this->safeName($photo->getImageName());

        if (null === $imageName) {
            return null;
        }

        $filters = $thumbnail ? [self::THUMBNAIL_FILTER, self::PREVIEW_FILTER] : [self::PREVIEW_FILTER];
        $candidates = [];

        foreach ($this->roots() as $root) {
            foreach ($filters as $filter) {
                $candidates[] = sprintf('%s/media/cache/%s/%s', $root, $filter, $imageName);
            }

            $candidates[] = sprintf('%s/photos/%s', $root, $imageName);
        }

        foreach ($candidates as $candidate) {
            if (is_file($candidate) && is_readable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Alle vorhandenen Dateien des Fotos, öffentlich und privat: Original,
     * Sicherung des unbearbeiteten Originals und jede Cache-Fassung.
     *
     * @return list<string>
     */
    public function allFiles(Photo $photo): array
    {
        $names = array_values(array_unique(array_filter([
            $this->safeName($photo->getImageName()),
            $this->safeName($photo->getBackupName()),
        ])));

        $files = [];

        foreach ($this->roots() as $root) {
            foreach ($names as $name) {
                $files[] = sprintf('%s/photos/%s', $root, $name);
                $files = [...$files, ...(glob(sprintf('%s/media/cache/*/%s', $root, $name)) ?: [])];
            }
        }

        return array_values(array_filter(array_unique($files), 'is_file'));
    }

    /**
     * @return list<string>
     */
    private function roots(): array
    {
        return [$this->hiddenPhotoDirectory, $this->projectDirectory . '/public'];
    }

    /** Nur ein schlichter Dateiname, nie ein Pfad oder ein Glob-Muster. */
    private function safeName(?string $name): ?string
    {
        if (null === $name || '' === $name || basename($name) !== $name || 1 === preg_match('/[*?\[\]]/', $name)) {
            return null;
        }

        return $name;
    }
}
