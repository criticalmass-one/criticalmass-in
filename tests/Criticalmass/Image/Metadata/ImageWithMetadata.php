<?php declare(strict_types=1);

namespace Tests\Criticalmass\Image\Metadata;

/**
 * Baut kleine Bilder mit echten EXIF-, XMP- und Textbloecken: Drehkennung,
 * Urheber und Aufnahmeort (Koordinaten im offenen Meer, kein echter Ort).
 */
final class ImageWithMetadata
{
    public const string SECRET = 'secret-owner';
    public const string XMP = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><exif:GPSLatitude>12,34.5N</exif:GPSLatitude>secret-owner</x:xmpmeta>';

    public static function jpeg(int $orientation = 6, bool $bigEndian = false, int $width = 120, int $height = 80): string
    {
        $jpeg = self::encode(static fn (\GdImage $image) => imagejpeg($image, null, 90), $width, $height);
        $icc = "ICC_PROFILE\0\x01\x01" . str_repeat('icc', 50);

        // Hinter dem JFIF-Kopf (SOI + APP0) alles, was Kameras und Programme anhaengen.
        return substr($jpeg, 0, 20)
            . self::segment(0xE1, "Exif\0\0" . self::exif($orientation, $bigEndian))
            . self::segment(0xE1, "http://ns.adobe.com/xap/1.0/\0" . self::XMP)
            . self::segment(0xE2, $icc)
            . self::segment(0xE2, "MPF\0" . self::SECRET)
            . self::segment(0xED, "Photoshop 3.0\0" . self::SECRET)
            . self::segment(0xFE, self::SECRET)
            . substr($jpeg, 20);
    }

    public static function plainJpeg(int $width = 120, int $height = 80): string
    {
        return self::encode(static fn (\GdImage $image) => imagejpeg($image, null, 90), $width, $height);
    }

    public static function png(int $orientation = 6): string
    {
        $png = self::encode(static fn (\GdImage $image) => imagepng($image));

        // Hinter Signatur (8) und IHDR (25).
        return substr($png, 0, 33)
            . self::pngChunk('eXIf', self::exif($orientation))
            . self::pngChunk('iTXt', "XML:com.adobe.xmp\0\0\0\0\0" . self::XMP)
            . self::pngChunk('tEXt', "Author\0" . self::SECRET)
            . self::pngChunk('tIME', "\x07\xEA\x0C\x1D\x0A\x00\x00")
            . substr($png, 33);
    }

    public static function webp(int $orientation = 6): string
    {
        $webp = self::encode(static fn (\GdImage $image) => imagewebp($image, null, 80));
        // GD schreibt die einfache Form ohne VP8X; mit Metadaten ist die erweiterte noetig.
        $header = "\x0C\0\0\0" . substr(pack('V', 119), 0, 3) . substr(pack('V', 79), 0, 3);
        $chunks = self::webpChunk('VP8X', $header) . substr($webp, 12)
            . self::webpChunk('EXIF', self::exif($orientation))
            . self::webpChunk('XMP ', self::XMP);

        return 'RIFF' . pack('V', \strlen($chunks) + 4) . 'WEBP' . $chunks;
    }

    public static function gif(): string
    {
        $gif = self::encode(static fn (\GdImage $image) => imagegif($image));
        $start = 13 + 3 * (2 ** ((\ord($gif[10]) & 0x07) + 1));
        $xmp = 'XMP DataXMP' . self::XMP . "\x01" . implode('', array_map(\chr(...), range(255, 0))) . "\0";

        return substr($gif, 0, $start)
            . "!\xFF\x0BNETSCAPE2.0\x03\x01\0\0\0"
            . "!\xFE" . \chr(\strlen(self::SECRET)) . self::SECRET . "\0"
            . "!\xFF\x0B" . $xmp
            . substr($gif, $start);
    }

    /** TIFF-Block mit Drehkennung, Urheber und einem Verzeichnis fuer den Aufnahmeort. */
    public static function exif(int $orientation, bool $bigEndian = false): string
    {
        [$s, $l] = $bigEndian ? ['n', 'N'] : ['v', 'V'];
        $text = self::SECRET . "\0";
        $textOffset = 8 + 2 + 3 * 12 + 4;
        $gpsOffset = $textOffset + \strlen($text) + (\strlen($text) & 1);
        $rationals = $gpsOffset + 2 + 4 * 12 + 4;
        $rational = static fn (int $degrees): string => pack($l . '6', $degrees, 1, 34, 1, 30, 1);

        return ($bigEndian ? "MM\0*" : "II*\0") . pack($l, 8)
            . pack($s, 3)
            . pack($s . $s . $l . $s . $s, 0x0112, 3, 1, $orientation, 0)
            . pack($s . $s . $l . $l, 0x8298, 2, \strlen($text), $textOffset)
            . pack($s . $s . $l . $l, 0x8825, 4, 1, $gpsOffset)
            . pack($l, 0)
            . str_pad($text, $gpsOffset - $textOffset, "\0")
            . pack($s, 4)
            . pack($s . $s . $l, 1, 2, 2) . "N\0\0\0"
            . pack($s . $s . $l . $l, 2, 5, 3, $rationals)
            . pack($s . $s . $l, 3, 2, 2) . "W\0\0\0"
            . pack($s . $s . $l . $l, 4, 5, 3, $rationals + 24)
            . pack($l, 0)
            . $rational(12) . $rational(45);
    }

    public static function segment(int $marker, string $payload): string
    {
        return "\xFF" . \chr($marker) . pack('n', \strlen($payload) + 2) . $payload;
    }

    public static function pngChunk(string $type, string $payload): string
    {
        return pack('N', \strlen($payload)) . $type . $payload . pack('N', crc32($type . $payload));
    }

    public static function webpChunk(string $type, string $payload): string
    {
        return $type . pack('V', \strlen($payload)) . $payload . (\strlen($payload) & 1 ? "\0" : '');
    }

    /**
     * @param callable(\GdImage): mixed $encoder
     */
    private static function encode(callable $encoder, int $width = 120, int $height = 80): string
    {
        $image = imagecreatetruecolor(max(1, $width), max(1, $height));
        \assert(false !== $image);

        // Ein Muster, an dem jede Aenderung der Bildpunkte auffiele.
        for ($x = 0; $x < $width; $x += 8) {
            for ($y = 0; $y < $height; $y += 8) {
                imagefilledrectangle($image, $x, $y, $x + 7, $y + 7, (($x * 37 + $y * 91) % 256) << 16 | (($x * 11) % 256) << 8 | (($y * 23) % 256));
            }
        }

        ob_start();
        $encoder($image);

        return (string) ob_get_clean();
    }
}
