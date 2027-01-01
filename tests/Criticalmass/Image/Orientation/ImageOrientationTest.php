<?php declare(strict_types=1);

namespace Tests\Criticalmass\Image\Orientation;

use App\Criticalmass\Image\Orientation\ImageOrientation;
use Imagine\Imagick\Imagine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

#[RequiresPhpExtension('imagick')]
#[RequiresPhpExtension('exif')]
final class ImageOrientationTest extends TestCase
{
    private const array UPRIGHT = [OrientedJpeg::WIDTH, OrientedJpeg::HEIGHT, 'red', 'blue', 'lime'];

    #[DataProvider('orientations')]
    public function testEveryOrientationEndsUpright(int $orientation): void
    {
        $source = OrientedJpeg::create($orientation);
        self::assertSame($orientation, OrientedJpeg::orientationOf($source), 'Voraussetzung: Die Vorlage traegt die Kennung.');

        $image = (new Imagine())->load($source);
        ImageOrientation::apply($image);
        $result = $image->get('jpeg');

        self::assertSame(self::UPRIGHT, OrientedJpeg::describe($result));
        self::assertSame(1, OrientedJpeg::orientationOf($result), 'Sonst drehte der Browser ein zweites Mal.');

        ImageOrientation::apply($image);
        self::assertSame(self::UPRIGHT, OrientedJpeg::describe($image->get('jpeg')), 'Ein zweiter Aufruf aendert nichts.');
    }

    public function testAVeryLargePhotoShrinksBeforeItIsTurned(): void
    {
        $source = new \Imagick();
        $source->newImage(10_000, 7_500, 'white');
        $source->setImageOrientation(6);
        $image = new \Imagine\Imagick\Image($source, new \Imagine\Image\Palette\RGB(), new \Imagine\Image\Metadata\MetadataBag());

        ImageOrientation::apply($image);

        self::assertSame([3000, 4000], [$image->getSize()->getWidth(), $image->getSize()->getHeight()]);
        self::assertSame(1, $source->getImageOrientation());
    }

    #[DataProvider('orientations')]
    public function testMarkingAJpegUprightChangesNothingButTheOrientation(int $orientation): void
    {
        $source = OrientedJpeg::createWithStaleOrientation($orientation);
        $marked = ImageOrientation::markJpegUpright($source);

        self::assertSame(1, OrientedJpeg::orientationOf($marked));
        self::assertSame(\strlen($source), \strlen($marked));
        self::assertLessThanOrEqual(1, \count(array_diff_assoc(str_split($source), str_split($marked))));
        self::assertSame(self::UPRIGHT, OrientedJpeg::describe($marked));
    }

    /** @return iterable<string, array{int}> */
    public static function orientations(): iterable
    {
        foreach (range(1, 8) as $orientation) {
            yield 'Kennung ' . $orientation => [$orientation];
        }
    }

    public function testBigEndianExifIsUnderstood(): void
    {
        $exif = "Exif\0\0MM\0*" . pack('N', 8) . pack('n', 2)
            . pack('nnNnn', 0x0100, 3, 1, 80, 0)
            . pack('nnNnn', 0x0112, 3, 1, 6, 0) . pack('N', 0);
        $jpeg = "\xFF\xD8\xFF\xE0\x00\x04ab\xFF\xE1" . pack('n', \strlen($exif) + 2) . $exif . "\xFF\xDA\x00\x02";

        $marked = ImageOrientation::markJpegUpright($jpeg);

        self::assertSame(str_replace(pack('nnNnn', 0x0112, 3, 1, 6, 0), pack('nnNnn', 0x0112, 3, 1, 1, 0), $jpeg), $marked);
        self::assertNotSame($jpeg, $marked);
    }

    #[DataProvider('unreadable')]
    public function testUnreadableContentIsReturnedUnchanged(string $content): void
    {
        self::assertSame($content, ImageOrientation::markJpegUpright($content));
    }

    /** @return iterable<string, array{string}> */
    public static function unreadable(): iterable
    {
        yield 'leer' => [''];
        yield 'kein JPEG' => ["\x89PNG\r\n\x1a\n"];
        yield 'abgeschnitten nach dem Marker' => ["\xFF\xD8\xFF\xE1"];
        yield 'Segmentlaenge null' => ["\xFF\xD8\xFF\xE1\x00\x00Exif\0\0"];
        yield 'nur Fuellbytes' => ["\xFF\xD8" . str_repeat("\xFF", 40)];
        yield 'unbekannte Byte-Reihenfolge' => ["\xFF\xD8\xFF\xE1\x00\x12Exif\0\0XX*\0" . pack('V', 8) . "\xFF\xDA"];
        yield 'Verzeichnis ausserhalb' => ["\xFF\xD8\xFF\xE1\x00\x12Exif\0\0II*\0" . pack('V', 4_000_000_000) . "\xFF\xDA"];
        yield 'mehr Eintraege als Platz' => ["\xFF\xD8\xFF\xE1\x00\x14Exif\0\0II*\0" . pack('V', 8) . "\xFF\xFF\xFF\xDA"];
    }
}
