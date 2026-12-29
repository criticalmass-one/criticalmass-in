<?php declare(strict_types=1);

namespace Tests\Criticalmass\Image\Metadata;

use App\Criticalmass\Image\Metadata\ExifBlock;
use App\Criticalmass\Image\Metadata\MetadataStripper;
use App\Criticalmass\Image\Metadata\UnreadableImageException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

#[RequiresPhpExtension('gd')]
#[RequiresPhpExtension('exif')]
final class MetadataStripperTest extends TestCase
{
    private const string PHOTO = __DIR__ . '/../../../PhotoGps/data/coords.jpg';

    /** Ein echtes Kamerafoto mit GPS, Vorschaubild, XMP und Farbprofil. */
    public function testCameraPhotoLosesEverythingButItsPixelsAndColourProfile(): void
    {
        $before = (string) file_get_contents(self::PHOTO);
        self::assertArrayHasKey('GPS', self::exif($before), 'Voraussetzung: Die Vorlage hat einen Aufnahmeort.');
        self::assertStringContainsString('ICC_PROFILE', $before);

        $result = (new MetadataStripper())->strip($before);

        self::assertTrue($result->hadLocation);
        self::assertSame([], self::metadataSections($result->content));
        self::assertStringNotContainsString('Exif', $result->content);
        self::assertStringNotContainsString('http://ns.adobe.com', $result->content);
        self::assertStringNotContainsString('Photoshop', $result->content);
        self::assertStringContainsString('ICC_PROFILE', $result->content);
        self::assertSamePixels($before, $result->content);
    }

    /** @return iterable<string, array{int, bool}> */
    public static function orientations(): iterable
    {
        foreach (range(2, 8) as $orientation) {
            yield $orientation . ' little endian' => [$orientation, false];
            yield $orientation . ' big endian' => [$orientation, true];
        }
    }

    #[DataProvider('orientations')]
    public function testJpegKeepsTheOrientationAsTheOnlyEntry(int $orientation, bool $bigEndian): void
    {
        $before = ImageWithMetadata::jpeg($orientation, $bigEndian);
        $exif = self::exif($before);
        self::assertSame($orientation, $exif['IFD0']['Orientation'] ?? null);
        self::assertSame('N', $exif['GPS']['GPSLatitudeRef'] ?? null);

        $result = (new MetadataStripper())->strip($before);

        self::assertTrue($result->hadLocation);
        self::assertSame(['IFD0' => ['Orientation' => $orientation]], self::metadataSections($result->content));
        self::assertStringNotContainsString(ImageWithMetadata::SECRET, $result->content);
        self::assertStringNotContainsString('GPS', $result->content);
        self::assertStringContainsString('ICC_PROFILE', $result->content);
        self::assertSamePixels($before, $result->content);
    }

    /** @return iterable<string, array{int}> */
    public static function meaninglessOrientations(): iterable
    {
        yield 'keine Angabe' => [0];
        yield 'aufrecht' => [1];
        yield 'ausserhalb der Norm' => [9];
    }

    #[DataProvider('meaninglessOrientations')]
    public function testUprightJpegCarriesNoExifAtAll(int $orientation): void
    {
        $result = (new MetadataStripper())->strip(ImageWithMetadata::jpeg($orientation));

        self::assertStringNotContainsString('Exif', $result->content);
    }

    public function testDamagedExifBlockIsRemovedLikeAnyOther(): void
    {
        $plain = ImageWithMetadata::plainJpeg();

        foreach (["II*\0\xFF\xFF\xFF\xFF", "MM\0*\0\0\0\x08\xFF\xFF", 'II', ''] as $exif) {
            $jpeg = substr($plain, 0, 20) . ImageWithMetadata::segment(0xE1, "Exif\0\0" . $exif) . substr($plain, 20);

            self::assertStringNotContainsString('Exif', (new MetadataStripper())->strip($jpeg)->content);
        }
    }

    /** Telefone haengen weitere Bilder (mit eigenem EXIF) und Videos hinter das Bild. */
    public function testWhatFollowsTheEndOfTheJpegIsRemoved(): void
    {
        $result = (new MetadataStripper())->strip(ImageWithMetadata::plainJpeg() . ImageWithMetadata::jpeg() . 'ftypmp42');

        self::assertStringNotContainsString(ImageWithMetadata::SECRET, $result->content);
        self::assertStringEndsWith("\xFF\xD9", $result->content);
        self::assertSame(1, substr_count($result->content, "\xFF\xD8\xFF"));
    }

    public function testPreviewWithinTheJfifHeaderIsRemoved(): void
    {
        $plain = ImageWithMetadata::plainJpeg();
        $jfif = ImageWithMetadata::segment(0xE0, substr($plain, 6, 12) . "\x02\x01" . 'previe');
        $jfxx = ImageWithMetadata::segment(0xE0, "JFXX\0\x13" . ImageWithMetadata::SECRET);
        $result = (new MetadataStripper())->strip("\xFF\xD8" . $jfif . $jfxx . substr($plain, 20));

        self::assertStringNotContainsString('previe', $result->content);
        self::assertStringNotContainsString(ImageWithMetadata::SECRET, $result->content);
        self::assertSamePixels($plain, $result->content);
    }

    public function testProgressiveJpegKeepsAllScans(): void
    {
        $image = imagecreatefromstring(ImageWithMetadata::plainJpeg());
        self::assertNotFalse($image);
        imageinterlace($image, true);
        ob_start();
        imagejpeg($image, null, 85);
        $plain = (string) ob_get_clean();
        self::assertGreaterThan(1, substr_count($plain, "\xFF\xDA"));

        $before = substr($plain, 0, 20) . ImageWithMetadata::segment(0xE1, "Exif\0\0" . ImageWithMetadata::exif(3)) . substr($plain, 20);
        $result = (new MetadataStripper())->strip($before);

        self::assertSame(['IFD0' => ['Orientation' => 3]], self::metadataSections($result->content));
        self::assertSamePixels($before, $result->content);
    }

    public function testPngKeepsOnlyTheOrientation(): void
    {
        $before = ImageWithMetadata::png(8);
        $result = (new MetadataStripper())->strip($before);

        self::assertTrue($result->hadLocation);
        self::assertStringNotContainsString(ImageWithMetadata::SECRET, $result->content);
        self::assertSame(1, preg_match('/eXIf(.{26})/s', $result->content, $match));
        self::assertSame(ExifBlock::withOrientation(8), $match[1] ?? null);

        foreach (['iTXt', 'tEXt', 'tIME'] as $chunk) {
            self::assertStringNotContainsString($chunk, $result->content);
        }

        self::assertSamePixels($before, $result->content);
    }

    public function testWebpKeepsOnlyTheOrientation(): void
    {
        $before = ImageWithMetadata::webp(6);
        $result = (new MetadataStripper())->strip($before);

        self::assertTrue($result->hadLocation);
        self::assertStringNotContainsString(ImageWithMetadata::SECRET, $result->content);
        self::assertStringNotContainsString('XMP ', $result->content);
        self::assertSame(0x08, \ord($result->content[20]), 'Der Kopf kuendigt genau das an, was noch folgt.');
        self::assertStringEndsWith((string) ExifBlock::withOrientation(6), $result->content);
        self::assertSamePixels($before, $result->content);

        // Aufrecht: kein EXIF-Block, kein Hinweis darauf.
        $upright = (new MetadataStripper())->strip(ImageWithMetadata::webp(1))->content;
        self::assertSame(0, \ord($upright[20]));
        self::assertStringNotContainsString('EXIF', $upright);
    }

    public function testGifKeepsTheLoopAndLosesCommentsAndXmp(): void
    {
        $before = ImageWithMetadata::gif();
        $result = (new MetadataStripper())->strip($before);

        self::assertTrue($result->hadLocation);
        self::assertStringContainsString('NETSCAPE2.0', $result->content);
        self::assertStringNotContainsString('XMP', $result->content);
        self::assertStringNotContainsString(ImageWithMetadata::SECRET, $result->content);
        self::assertSamePixels($before, $result->content);
    }

    /** @return iterable<string, array{string}> */
    public static function images(): iterable
    {
        yield 'jpeg' => [ImageWithMetadata::jpeg()];
        yield 'png' => [ImageWithMetadata::png()];
        yield 'webp' => [ImageWithMetadata::webp()];
        yield 'gif' => [ImageWithMetadata::gif()];
    }

    #[DataProvider('images')]
    public function testStrippingTwiceChangesNothingMore(string $image): void
    {
        $once = (new MetadataStripper())->strip($image);
        $twice = (new MetadataStripper())->strip($once->content);

        self::assertSame($once->content, $twice->content);
        self::assertFalse($twice->hadLocation);
    }

    /** An jeder Stelle abgeschnitten: entweder eine Ausnahme oder nichts Unbereinigtes. */
    #[DataProvider('images')]
    public function testTruncatedImageIsRejected(string $image): void
    {
        for ($length = 0, $end = \strlen($image); $length < $end; $length += 7) {
            try {
                (new MetadataStripper())->strip(substr($image, 0, $length));
                self::fail(sprintf('Nach %d von %d Byte abgeschnitten, aber angenommen.', $length, $end));
            } catch (UnreadableImageException $exception) {
                self::assertStringNotContainsString(ImageWithMetadata::SECRET, $exception->getMessage());
            }
        }
    }

    /** @return iterable<string, array{string}> */
    public static function rejected(): iterable
    {
        yield 'leer' => [''];
        yield 'kein Bild' => ['<html>not an image</html>'];
        yield 'TIFF' => [ImageWithMetadata::exif(6)];
        yield 'PNG mit falscher Pruefsumme' => [substr_replace(ImageWithMetadata::png(), 'X', 45, 1)];
        yield 'JPEG ohne Bilddaten' => ["\xFF\xD8\xFF\xD9"];
    }

    #[DataProvider('rejected')]
    public function testUnreadableContentIsRejected(string $content): void
    {
        $this->expectException(UnreadableImageException::class);
        (new MetadataStripper())->strip($content);
    }

    /**
     * @return array<string, mixed>
     */
    private static function exif(string $jpeg): array
    {
        $stream = fopen('php://memory', 'w+b');
        self::assertNotFalse($stream);
        fwrite($stream, $jpeg);
        rewind($stream);
        $exif = @exif_read_data($stream, null, true);

        return \is_array($exif) ? $exif : [];
    }

    /**
     * @return array<string, mixed> was ausser den Angaben ueber die Datei selbst noch im Bild steht
     */
    private static function metadataSections(string $jpeg): array
    {
        return array_diff_key(self::exif($jpeg), ['FILE' => true, 'COMPUTED' => true]);
    }

    private static function assertSamePixels(string $expected, string $actual): void
    {
        self::assertSame(self::pixels($expected), self::pixels($actual), 'Die Bildpunkte haben sich geaendert.');
    }

    private static function pixels(string $image): string
    {
        $decoded = imagecreatefromstring($image);
        self::assertNotFalse($decoded);
        ob_start();
        imagebmp($decoded, null, false);

        return hash('sha256', (string) ob_get_clean());
    }
}
