<?php declare(strict_types=1);

namespace Tests\Criticalmass\Image\Guard;

use App\Criticalmass\Image\Guard\HeifSignature;
use App\Criticalmass\Image\Guard\ImageBombGuard;
use App\Criticalmass\Image\Guard\ImageLimits;
use App\Criticalmass\Image\Guard\UnsafeImageException;
use PHPUnit\Framework\TestCase;

/**
 * Fund G2: Eine Datei von wenigen Kilobyte kann ImageMagick Gigabytes und
 * Minuten kosten — ein PNG mit 100.000 × 100.000 Pixeln im Kopf, ein GIF mit
 * tausenden Einzelbildern. Der Waechter liest nur Kopf und Blockstruktur und
 * dekodiert nichts.
 */
final class ImageBombGuardTest extends TestCase
{
    public static function png(int $width, int $height): string
    {
        $ihdr = pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0);

        return "\x89PNG\r\n\x1a\n"
            . pack('N', 13) . 'IHDR' . $ihdr . pack('N', crc32('IHDR' . $ihdr))
            . pack('N', 0) . 'IEND' . pack('N', crc32('IEND'));
    }

    public static function gif(int $frames, int $width = 10, int $height = 10, int $frameWidth = 10, int $frameHeight = 10): string
    {
        $gif = 'GIF89a' . pack('vv', $width, $height) . "\x00\x00\x00";

        for ($i = 0; $i < $frames; ++$i) {
            // Grafiksteuerung (Erweiterung), dann Bildbeschreibung mit winzigen LZW-Daten.
            $gif .= "\x21\xF9\x04\x00\x0A\x00\x00\x00";
            $gif .= "\x2C" . pack('vvvv', 0, 0, $frameWidth, $frameHeight) . "\x00";
            $gif .= "\x02\x02\x4C\x01\x00";
        }

        return $gif . "\x3B";
    }

    public static function animatedWebp(int $frames, int $frameWidth = 10, int $frameHeight = 10): string
    {
        $uint24 = static fn (int $value): string => substr(pack('V', $value), 0, 3);

        $vp8x = 'VP8X' . pack('V', 10) . "\x02\x00\x00\x00" . $uint24(9) . $uint24(9);
        $chunks = $vp8x;

        for ($i = 0; $i < $frames; ++$i) {
            $payload = $uint24(0) . $uint24(0) . $uint24($frameWidth - 1) . $uint24($frameHeight - 1) . $uint24(100) . "\x00";
            $chunks .= 'ANMF' . pack('V', \strlen($payload)) . $payload;
        }

        return 'RIFF' . pack('V', 4 + \strlen($chunks)) . 'WEBP' . $chunks;
    }

    private static function jpeg(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        ob_start();
        imagejpeg($image);

        return (string) ob_get_clean();
    }

    public function testAnOrdinaryPhotoPasses(): void
    {
        $inspection = (new ImageBombGuard())->inspect(self::jpeg(400, 300));

        self::assertSame('image/jpeg', $inspection->mimeType);
        self::assertSame(400, $inspection->width);
        self::assertSame(1, $inspection->frames);
    }

    public function testAPixelFloodIsRejected(): void
    {
        $this->expectException(UnsafeImageException::class);
        $this->expectExceptionMessage('zu groß');

        (new ImageBombGuard())->inspect(self::png(100_000, 100_000));
    }

    public function testALongButNarrowImageIsRejected(): void
    {
        $this->expectException(UnsafeImageException::class);

        (new ImageBombGuard())->inspect(self::png(1, 50_000));
    }

    public function testAModernSmartphonePhotoStillPasses(): void
    {
        // 200-Megapixel-Sensoren speichern meist 12 oder 50 MP; 50 MP muessen durch.
        $inspection = (new ImageBombGuard())->inspect(self::png(8160, 6120));

        self::assertSame(8160, $inspection->width);
    }

    public function testAGifWithTooManyFramesIsRejected(): void
    {
        $this->expectException(UnsafeImageException::class);
        $this->expectExceptionMessage('Einzelbilder');

        (new ImageBombGuard())->inspect(self::gif(ImageLimits::upload()->maxFrames + 1));
    }

    public function testAGifFrameLargerThanItsCanvasIsRejected(): void
    {
        $this->expectException(UnsafeImageException::class);

        (new ImageBombGuard())->inspect(self::gif(1, 10, 10, 65_000, 65_000));
    }

    public function testAnAnimationWithTooManyPixelsInTotalIsRejected(): void
    {
        $this->expectException(UnsafeImageException::class);

        // 50 Einzelbilder zu je 4000 × 4000 = 800 Megapixel.
        (new ImageBombGuard())->inspect(self::gif(50, 4000, 4000, 4000, 4000));
    }

    public function testAShortAnimatedGifPasses(): void
    {
        $inspection = (new ImageBombGuard())->inspect(self::gif(12));

        self::assertSame(12, $inspection->frames);
    }

    public function testAnAnimatedWebpWithTooManyFramesIsRejected(): void
    {
        $guard = new ImageBombGuard();
        self::assertSame(3, $guard->inspect(self::animatedWebp(3))->frames);

        $this->expectException(UnsafeImageException::class);
        $guard->inspect(self::animatedWebp(ImageLimits::upload()->maxFrames + 1));
    }

    public function testAWebpFrameLargerThanItsCanvasIsRejected(): void
    {
        $this->expectException(UnsafeImageException::class);

        (new ImageBombGuard())->inspect(self::animatedWebp(1, 60_000, 60_000));
    }

    /**
     * Fund F1: ImageMagick erkennt das Format selbst. Text, MVG und SVG duerfen
     * gar nicht erst als Bild durchgehen.
     *
     * @return array<string, array{0: string}>
     */
    public static function keineBilder(): array
    {
        return [
            'MVG' => ["push graphic-context\nviewbox 0 0 640 480\nimage over 0,0 0,0 'text:/etc/passwd'\npop graphic-context\n"],
            'SVG' => ['<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><image href="text:/etc/passwd"/></svg>'],
            'Text' => ["APP_SECRET=geheim\n"],
            'PS' => ["%!PS-Adobe-3.0\n"],
            'leer' => [''],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('keineBilder')]
    public function testNonRasterFilesAreRejected(string $bytes): void
    {
        $this->expectException(UnsafeImageException::class);

        (new ImageBombGuard())->inspect($bytes);
    }

    public function testRenderingAllowsSomewhatLargerImagesThanUpload(): void
    {
        $png = self::png(14_000, 8_000);

        ImageBombGuard::forRendering()->inspect($png);

        $this->expectException(UnsafeImageException::class);
        (new ImageBombGuard())->inspect($png);
    }

    public function testTheGuardIsFast(): void
    {
        $gif = self::gif(ImageLimits::upload()->maxFrames);
        $start = microtime(true);

        for ($i = 0; $i < 100; ++$i) {
            (new ImageBombGuard())->inspect($gif);
        }

        self::assertLessThan(3.0, microtime(true) - $start);
    }

    public function testHeifIsRecognisedByItsBrand(): void
    {
        $ftyp = static fn (string $major, string $compatible = ''): string => pack('N', 16 + \strlen($compatible)) . 'ftyp' . $major . "\x00\x00\x00\x00" . $compatible;

        self::assertTrue(HeifSignature::matches($ftyp('heic', 'mif1heic')));
        self::assertTrue(HeifSignature::matches($ftyp('mif1', 'heic')));
        self::assertFalse(HeifSignature::matches($ftyp('isom', 'mp41')), 'MP4 ist kein HEIF.');
        self::assertFalse(HeifSignature::matches("push graphic-context\n"));
        self::assertFalse(HeifSignature::matches(self::png(10, 10)));
        self::assertFalse(HeifSignature::matches(''));
    }
}
