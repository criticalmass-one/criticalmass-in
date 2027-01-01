<?php declare(strict_types=1);

namespace App\Criticalmass\Image\Orientation;

use Imagine\Image\ImageInterface;
use Imagine\Imagick\Image as ImagickImage;

/**
 * Kameras legen Hochformat oft quer ab und vermerken die Drehung nur im EXIF
 * (Orientation, 2 bis 8). Verkleinerte Fassungen tragen kein EXIF mehr: Ohne
 * Drehen der Bildpunkte laegen sie auf der Seite.
 */
final class ImageOrientation
{
    private const int UPRIGHT = 1;

    /**
     * Drehen braucht das Bild zweimal. Ab rund 67 Megapixeln passen beide nicht
     * mehr in die Grenzen von ImagickResourceLimits.
     */
    private const int MAX_PIXELS = 60_000_000;

    /** Lange Seite, auf die groessere Bilder vorher schrumpfen; die groesste Fassung hat 2000. */
    private const int SHRUNK_SIDE = 4000;

    /**
     * Dreht die Bildpunkte so, wie die Kennung es vorgibt, und setzt sie auf
     * "aufrecht" zurueck — sonst drehte der Browser ein zweites Mal.
     *
     * Sehr grosse Bilder werden dabei verkleinert. GD-Bilder bleiben
     * unveraendert, sie kennen keine Kennung.
     */
    public static function apply(ImageInterface $image): void
    {
        if (!$image instanceof ImagickImage) {
            return;
        }

        $imagick = $image->getImagick();
        $orientation = self::orientationOf($imagick);

        if ($orientation < 2 || $orientation > 8) {
            return;
        }

        $width = $imagick->getImageWidth();
        $height = $imagick->getImageHeight();

        if ($width * $height > self::MAX_PIXELS) {
            $factor = self::SHRUNK_SIDE / max($width, $height);
            // scaleImage() rechnet zeilenweise; resizeImage() legt ein weiteres grosses Zwischenbild an.
            $imagick->scaleImage(max(1, (int) round($width * $factor)), max(1, (int) round($height * $factor)));
        }

        $turned = match ($orientation) {
            \Imagick::ORIENTATION_TOPRIGHT => $imagick->flopImage(),
            \Imagick::ORIENTATION_BOTTOMRIGHT => $imagick->rotateImage('none', 180),
            \Imagick::ORIENTATION_BOTTOMLEFT => $imagick->flipImage(),
            \Imagick::ORIENTATION_LEFTTOP => $imagick->transposeImage(),
            \Imagick::ORIENTATION_RIGHTTOP => $imagick->rotateImage('none', 90),
            \Imagick::ORIENTATION_RIGHTBOTTOM => $imagick->transverseImage(),
            default => $imagick->rotateImage('none', 270),
        };

        if (!$turned) {
            return;
        }

        $imagick->setImagePage(0, 0, 0, 0);
        self::markUpright($image);
    }

    /** Aus der Datei gelesen, also nicht auf die Werte der Imagick-Konstanten beschraenkt. */
    private static function orientationOf(\Imagick $imagick): int
    {
        return $imagick->getImageOrientation();
    }

    /** Setzt nur die Kennung zurueck, die Bildpunkte bleiben, wie sie sind. */
    public static function markUpright(ImageInterface $image): void
    {
        if ($image instanceof ImagickImage) {
            $image->getImagick()->setImageOrientation(self::UPRIGHT);
        }
    }

    /**
     * Wie markUpright(), aber auf den Bytes einer JPEG-Datei. Ohne lesbare
     * Kennung kommt der Inhalt unveraendert zurueck.
     */
    public static function markJpegUpright(string $content): string
    {
        $position = self::jpegOrientationOffset($content);

        if (null === $position) {
            return $content;
        }

        [$offset, $littleEndian] = $position;

        return substr_replace($content, pack($littleEndian ? 'v' : 'n', self::UPRIGHT), $offset, 2);
    }

    /**
     * @return array{int, bool}|null Stelle des Werts und ob er Little Endian ist
     */
    private static function jpegOrientationOffset(string $content): ?array
    {
        $length = \strlen($content);

        if (!str_starts_with($content, "\xFF\xD8")) {
            return null;
        }

        $position = 2;

        while ($position + 4 <= $length && "\xFF" === $content[$position]) {
            $marker = \ord($content[$position + 1]);

            // Fuellbyte vor einem Marker.
            if (0xFF === $marker) {
                ++$position;

                continue;
            }

            // Ab den Bilddaten folgt kein EXIF mehr.
            if (0xDA === $marker || 0xD9 === $marker) {
                return null;
            }

            $size = self::unsigned($content, $position + 2, 2, false);

            if (null === $size || $size < 2) {
                return null;
            }

            if (0xE1 === $marker && "Exif\0\0" === substr($content, $position + 4, 6)) {
                return self::tiffOrientationOffset($content, $position + 10, min($length, $position + 2 + $size));
            }

            $position += 2 + $size;
        }

        return null;
    }

    /**
     * @return array{int, bool}|null
     */
    private static function tiffOrientationOffset(string $content, int $start, int $end): ?array
    {
        $littleEndian = match (substr($content, $start, 4)) {
            "II*\0" => true,
            "MM\0*" => false,
            default => null,
        };

        $directory = null === $littleEndian ? null : self::unsigned($content, $start + 4, 4, $littleEndian);

        if (null === $littleEndian || null === $directory || $start + $directory + 2 > $end) {
            return null;
        }

        $directory += $start;
        $entries = (int) self::unsigned($content, $directory, 2, $littleEndian);

        for ($i = 0; $i < $entries; ++$i) {
            $entry = $directory + 2 + 12 * $i;

            if ($entry + 12 > $end) {
                return null;
            }

            if (0x0112 === self::unsigned($content, $entry, 2, $littleEndian)) {
                // Nur ein einzelner SHORT steht direkt im Eintrag.
                return 3 === self::unsigned($content, $entry + 2, 2, $littleEndian) ? [$entry + 8, $littleEndian] : null;
            }
        }

        return null;
    }

    private static function unsigned(string $content, int $offset, int $bytes, bool $littleEndian): ?int
    {
        $raw = substr($content, $offset, $bytes);

        if (\strlen($raw) !== $bytes) {
            return null;
        }

        $value = unpack(2 === $bytes ? ($littleEndian ? 'v' : 'n') : ($littleEndian ? 'V' : 'N'), $raw);

        return false === $value ? null : $value[1];
    }
}
