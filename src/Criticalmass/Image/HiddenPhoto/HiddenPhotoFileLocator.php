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
        /** Ablage der Originale; ohne Angabe `public/photos`. */
        private readonly ?string $uploadDestinationPhoto = null,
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

        foreach ($this->roots() as $root => $photoDirectory) {
            foreach ($filters as $filter) {
                $candidates[] = sprintf('%s/media/cache/%s/%s', $root, $filter, $imageName);
            }

            $candidates[] = sprintf('%s/%s', $photoDirectory, $imageName);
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
        return $this->filesNamed([$photo->getImageName(), $photo->getBackupName()]);
    }

    /**
     * Wie {@see allFiles()}, für die Dateinamen eines Fotos.
     *
     * @param list<?string> $names
     *
     * @return list<string>
     */
    public function filesNamed(array $names): array
    {
        $names = array_values(array_unique(array_filter(array_map($this->safeName(...), $names))));
        $files = [];

        foreach ($this->roots() as $root => $photoDirectory) {
            foreach ($names as $name) {
                $files[] = sprintf('%s/%s', $photoDirectory, $name);
                $files = [...$files, ...(glob(sprintf('%s/media/cache/*/%s', $root, $name)) ?: [])];
            }
        }

        return array_values(array_filter(array_unique($files), 'is_file'));
    }

    /**
     * Das private und das öffentliche Verzeichnis, je mit dem Ort der Originale.
     *
     * @return array<string, string>
     */
    private function roots(): array
    {
        $publicRoot = $this->projectDirectory . '/public';

        return [
            $this->hiddenPhotoDirectory => $this->hiddenPhotoDirectory . '/photos',
            $publicRoot => rtrim($this->uploadDestinationPhoto ?? $publicRoot . '/photos', '/'),
        ];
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
