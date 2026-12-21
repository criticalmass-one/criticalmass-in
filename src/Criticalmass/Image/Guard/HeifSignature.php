<?php declare(strict_types=1);

namespace App\Criticalmass\Image\Guard;

/**
 * Erkennt HEIC/HEIF an der ftyp-Box (ISO-BMFF), bevor ImageMagick die Datei
 * sieht (Fund F1 der Sicherheitspruefung vom 21.12.2026).
 *
 * Ohne diese Pruefung entschied nur die Dateiendung: Eine MVG- oder SVG-Datei
 * unter dem Namen x.heic las ImageMagick als das, was ihre ersten Bytes
 * sagten, und rendert dabei Serverdateien oder ruft Adressen ab.
 */
final class HeifSignature
{
    /** HEIF-Marken (major oder compatible brand) nach ISO/IEC 23008-12. */
    public const array BRANDS = ['heic', 'heix', 'heim', 'heis', 'hevc', 'hevx', 'hevm', 'hevs', 'mif1', 'mif2', 'msf1'];

    public static function matches(string $header): bool
    {
        if (\strlen($header) < 16 || 'ftyp' !== substr($header, 4, 4)) {
            return false;
        }

        $boxSize = unpack('N', substr($header, 0, 4))[1];

        if ($boxSize < 16 || $boxSize > 4096) {
            return false;
        }

        $box = substr($header, 0, min($boxSize, \strlen($header)));

        // major brand (8..12), minor version (12..16), danach compatible brands.
        $brands = [substr($box, 8, 4)];

        for ($offset = 16; $offset + 4 <= \strlen($box); $offset += 4) {
            $brands[] = substr($box, $offset, 4);
        }

        return [] !== array_intersect($brands, self::BRANDS);
    }

    public static function matchesFile(string $path): bool
    {
        $handle = @fopen($path, 'rb');

        if (false === $handle) {
            return false;
        }

        try {
            $header = fread($handle, 4096);
        } finally {
            fclose($handle);
        }

        return false !== $header && self::matches($header);
    }
}
