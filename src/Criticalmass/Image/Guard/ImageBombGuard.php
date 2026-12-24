<?php declare(strict_types=1);

namespace App\Criticalmass\Image\Guard;

/**
 * Prueft ein Bild vor jeder Berechnung, ohne es zu dekodieren: Format,
 * Abmessungen und Zahl der Einzelbilder (Fund G2/G10 der Sicherheitspruefung
 * vom 21.12.2026).
 *
 * Gelesen werden nur Kopfdaten (getimagesize) und bei GIF und WebP die
 * Blockstruktur, beides in linearer Zeit und ohne ImageMagick. Deshalb laeuft
 * die Pruefung beim Upload (alle Bildfelder, /addphoto, /upload/file), vor
 * jeder Liip-Fassung (GuardedImageLoader) und vor der Vorschau der
 * Upload-Kandidaten.
 *
 * Angenommen werden nur Rasterformate, die ImageMagick ueber einen festen
 * Coder liest. Was getimagesize nicht erkennt (SVG, MVG, Text, …), faellt
 * durch.
 */
final class ImageBombGuard
{
    private readonly ImageLimits $limits;

    public function __construct(?ImageLimits $limits = null)
    {
        $this->limits = $limits ?? ImageLimits::upload();
    }

    public static function forRendering(): self
    {
        return new self(ImageLimits::rendering());
    }

    /** @var array<int, array{0: string, 1: string}> Typ => [MIME, ImageMagick-Coder] */
    private const array FORMATS = [
        \IMAGETYPE_JPEG => ['image/jpeg', 'jpeg'],
        \IMAGETYPE_PNG => ['image/png', 'png'],
        \IMAGETYPE_GIF => ['image/gif', 'gif'],
        \IMAGETYPE_WEBP => ['image/webp', 'webp'],
    ];

    /**
     * @throws UnsafeImageException
     */
    public function inspect(string $bytes): ImageInspection
    {
        $info = @getimagesizefromstring($bytes);

        if (false === $info || !isset(self::FORMATS[$info[2]])) {
            throw new UnsafeImageException('Die Datei ist kein gültiges Bild (unterstützt: JPEG, PNG, GIF, WebP).');
        }

        [$mimeType, $format] = self::FORMATS[$info[2]];
        $width = (int) $info[0];
        $height = (int) $info[1];

        self::assertDimensions($width, $height, $this->limits);

        $frames = match ($info[2]) {
            \IMAGETYPE_GIF => $this->gifFrames($bytes, $width, $height),
            \IMAGETYPE_WEBP => $this->webpFrames($bytes, $width, $height),
            default => 1,
        };

        if ($frames > 1 && $frames * $width * $height > $this->limits->maxAnimationPixels) {
            throw new UnsafeImageException('Die Animation ist zu groß.');
        }

        return new ImageInspection($info[2], $mimeType, $format, $width, $height, $frames);
    }

    /**
     * @throws UnsafeImageException
     */
    public function inspectFile(string $path): ImageInspection
    {
        $bytes = @file_get_contents($path);

        if (false === $bytes) {
            throw new UnsafeImageException('Die Bilddatei konnte nicht gelesen werden.');
        }

        return $this->inspect($bytes);
    }

    /**
     * @throws UnsafeImageException
     */
    public static function assertDimensions(int $width, int $height, ?ImageLimits $limits = null): void
    {
        $limits ??= ImageLimits::upload();

        if ($width < 1 || $height < 1) {
            throw new UnsafeImageException('Das Bild hat keine gültigen Abmessungen.');
        }

        if ($width > $limits->maxWidth || $height > $limits->maxHeight || $width * $height > $limits->maxPixels) {
            throw new UnsafeImageException(sprintf(
                'Das Bild ist zu groß (%d × %d Pixel). Erlaubt sind höchstens %d × %d Pixel und %d Megapixel.',
                $width,
                $height,
                $limits->maxWidth,
                $limits->maxHeight,
                intdiv($limits->maxPixels, 1_000_000),
            ));
        }
    }

    /**
     * Zaehlt die Einzelbilder eines GIF und prueft deren Abmessungen. Ein
     * Einzelbild darf groesser sein als die Leinwand im Kopf — ImageMagick
     * dekodiert es trotzdem in voller Groesse.
     *
     * @throws UnsafeImageException
     */
    private function gifFrames(string $bytes, int $width, int $height): int
    {
        $length = \strlen($bytes);
        $position = 13;
        $flags = \ord($bytes[10] ?? "\0");

        if ($flags & 0x80) {
            $position += 3 * (2 ** (($flags & 0x07) + 1));
        }

        $frames = 0;

        while ($position < $length) {
            $marker = \ord($bytes[$position]);

            if (0x3B === $marker) {
                break;
            }

            if (0x21 === $marker) {
                $position = self::skipGifSubBlocks($bytes, $position + 2, $length);

                continue;
            }

            // ImageMagick ueberspringt jedes andere Byte zwischen den Bloecken und
            // liest danach weiter (coders/gif.c: `if (c != ',') continue;`). Wer
            // hier abbraeche, saehe die Einzelbilder hinter einem Fuellbyte nicht.
            if (0x2C !== $marker) {
                ++$position;

                continue;
            }

            if ($position + 10 > $length) {
                break;
            }

            $frameWidth = self::uint16($bytes, $position + 5);
            $frameHeight = self::uint16($bytes, $position + 7);
            $frameFlags = \ord($bytes[$position + 9]);
            self::assertDimensions(max(1, $frameWidth), max(1, $frameHeight), $this->limits);

            if (++$frames > $this->limits->maxFrames) {
                throw new UnsafeImageException(sprintf('Die Animation hat zu viele Einzelbilder (höchstens %d).', $this->limits->maxFrames));
            }

            if ($frames * max($width * $height, $frameWidth * $frameHeight) > $this->limits->maxAnimationPixels && $frames > 1) {
                throw new UnsafeImageException('Die Animation ist zu groß.');
            }

            $position += 10;

            if ($frameFlags & 0x80) {
                $position += 3 * (2 ** (($frameFlags & 0x07) + 1));
            }

            // LZW-Mindestcodelaenge, dann die Datenbloecke.
            $position = self::skipGifSubBlocks($bytes, $position + 1, $length);
        }

        return max(1, $frames);
    }

    private static function skipGifSubBlocks(string $bytes, int $position, int $length): int
    {
        while ($position < $length) {
            $size = \ord($bytes[$position]);
            ++$position;

            if (0 === $size) {
                break;
            }

            $position += $size;
        }

        return $position;
    }

    /**
     * Zaehlt die ANMF-Bloecke eines animierten WebP und prueft deren Abmessungen.
     *
     * @throws UnsafeImageException
     */
    private function webpFrames(string $bytes, int $width, int $height): int
    {
        $length = \strlen($bytes);
        $position = 12;
        $frames = 0;

        while ($position + 8 <= $length) {
            $fourcc = substr($bytes, $position, 4);
            $size = unpack('V', substr($bytes, $position + 4, 4))[1];
            $payload = $position + 8;

            if ('ANMF' === $fourcc && $payload + 12 <= $length) {
                $frameWidth = self::uint24($bytes, $payload + 6) + 1;
                $frameHeight = self::uint24($bytes, $payload + 9) + 1;
                self::assertDimensions($frameWidth, $frameHeight, $this->limits);

                if (++$frames > $this->limits->maxFrames) {
                    throw new UnsafeImageException(sprintf('Die Animation hat zu viele Einzelbilder (höchstens %d).', $this->limits->maxFrames));
                }
            }

            $position = $payload + $size + ($size & 1);
        }

        return max(1, $frames);
    }

    private static function uint16(string $bytes, int $offset): int
    {
        return \ord($bytes[$offset]) | (\ord($bytes[$offset + 1]) << 8);
    }

    private static function uint24(string $bytes, int $offset): int
    {
        return \ord($bytes[$offset]) | (\ord($bytes[$offset + 1]) << 8) | (\ord($bytes[$offset + 2]) << 16);
    }
}
