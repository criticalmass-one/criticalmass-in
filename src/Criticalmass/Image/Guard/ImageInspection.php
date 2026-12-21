<?php declare(strict_types=1);

namespace App\Criticalmass\Image\Guard;

/**
 * Was ImageBombGuard ueber ein Bild weiss, ohne es zu dekodieren.
 */
final readonly class ImageInspection
{
    public function __construct(
        public int $type,
        public string $mimeType,
        /** ImageMagick-Coder, mit dem das Bild gelesen werden muss (jpeg, png, …). */
        public string $format,
        public int $width,
        public int $height,
        public int $frames,
    ) {
    }

    public function pixels(): int
    {
        return $this->width * $this->height;
    }
}
