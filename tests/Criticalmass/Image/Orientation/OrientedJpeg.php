<?php declare(strict_types=1);

namespace Tests\Criticalmass\Image\Orientation;

/** Testfotos, deren Motiv aufrecht hochkant steht: oben rot, unten links blau, unten rechts gruen. */
final class OrientedJpeg
{
    public const int WIDTH = 80;
    public const int HEIGHT = 120;

    /**
     * Legt das Motiv so ab, wie eine Kamera es mit dieser Kennung taete.
     *
     * @param int<1, 8> $orientation
     */
    public static function create(int $orientation, int $scale = 1): string
    {
        $image = self::upright($scale);

        // Jeweils die Umkehrung dessen, was die Kennung zum Aufrichten verlangt.
        match ($orientation) {
            2 => $image->flopImage(),
            3 => $image->rotateImage('none', 180),
            4 => $image->flipImage(),
            5 => $image->transposeImage(),
            6 => $image->rotateImage('none', 270),
            7 => $image->transverseImage(),
            8 => $image->rotateImage('none', 90),
            default => null,
        };

        return self::encode($image, $orientation);
    }

    /**
     * Das Motiv liegt aufrecht, die Kennung behauptet etwas anderes.
     *
     * @param int<1, 8> $orientation
     */
    public static function createWithStaleOrientation(int $orientation): string
    {
        return self::encode(self::upright(1), $orientation);
    }

    /** @return array{int, int, string, string, string} Breite, Hoehe, Farbe oben, unten links, unten rechts */
    public static function describe(string $content): array
    {
        $image = new \Imagick();
        $image->readImageBlob($content);
        [$width, $height] = [$image->getImageWidth(), $image->getImageHeight()];

        return [
            $width,
            $height,
            self::colour($image, intdiv($width, 2), intdiv($height, 4)),
            self::colour($image, intdiv($width, 4), intdiv($height * 3, 4)),
            self::colour($image, intdiv($width * 3, 4), intdiv($height * 3, 4)),
        ];
    }

    /** Die Kennung, wie ein Browser sie laese; 1 auch ohne EXIF. */
    public static function orientationOf(string $content): int
    {
        $file = tempnam(sys_get_temp_dir(), 'cm-orientation');
        \assert(\is_string($file));
        file_put_contents($file, $content);
        $exif = @exif_read_data($file);
        unlink($file);

        return \is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
    }

    private static function upright(int $scale): \Imagick
    {
        $image = new \Imagick();
        $image->newImage(self::WIDTH * $scale, self::HEIGHT * $scale, 'red');

        foreach (['blue' => 0, 'lime' => self::WIDTH / 2] as $colour => $left) {
            $part = new \Imagick();
            $part->newImage((int) (self::WIDTH / 2 * $scale), (int) (self::HEIGHT / 2 * $scale), $colour);
            $image->compositeImage($part, \Imagick::COMPOSITE_OVER, (int) ($left * $scale), (int) (self::HEIGHT / 2 * $scale));
        }

        return $image;
    }

    /** @param int<1, 8> $orientation */
    private static function encode(\Imagick $image, int $orientation): string
    {
        $image->setImagePage(0, 0, 0, 0);
        $image->setImageFormat('jpeg');
        $image->setImageCompressionQuality(95);
        $image->setImageProfile('exif', "Exif\0\0II*\0" . pack('V', 8) . pack('v', 1) . pack('vvVvv', 0x0112, 3, 1, $orientation, 0) . pack('V', 0));
        $image->setImageOrientation($orientation);

        return $image->getImageBlob();
    }

    private static function colour(\Imagick $image, int $x, int $y): string
    {
        $colour = $image->getImagePixelColor($x, $y)->getColor();

        return match (true) {
            $colour['r'] > 200 && $colour['g'] < 80 && $colour['b'] < 80 => 'red',
            $colour['g'] > 200 && $colour['r'] < 80 && $colour['b'] < 80 => 'lime',
            $colour['b'] > 200 && $colour['r'] < 80 && $colour['g'] < 80 => 'blue',
            default => implode(',', $colour),
        };
    }
}
