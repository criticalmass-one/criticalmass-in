<?php declare(strict_types=1);

namespace Tests\Criticalmass\Image\PhotoManipulator;

use App\Criticalmass\Image\PhotoManipulator\PhotoInterface\ManipulateablePhotoInterface;
use App\Criticalmass\Image\PhotoManipulator\PhotoManipulator;
use App\Criticalmass\Image\PhotoManipulator\Storage\PhotoStorageInterface;
use Doctrine\Persistence\ManagerRegistry;
use Imagine\Image\ImageInterface;
use Imagine\Imagick\Imagine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * Eine JPEG-Datei traegt im EXIF-Block ein eigenes kleines Vorschaubild und
 * oft den Aufnahmeort. Beides darf die zensierte Datei nicht mehr enthalten —
 * das Vorschaubild zeigte sonst weiter, was im Bild unkenntlich gemacht wurde.
 *
 * Nur mit Imagick aussagekraeftig: GD schreibt nie Metadaten.
 */
#[RequiresPhpExtension('imagick')]
#[RequiresPhpExtension('exif')]
final class CensoredFileMetadataTest extends TestCase
{
    private const string SOURCE = __DIR__ . '/../../../PhotoGps/data/coords.jpg';

    private ?string $file = null;

    protected function tearDown(): void
    {
        if (null !== $this->file && is_file($this->file)) {
            unlink($this->file);
        }
    }

    public function testCensoredFileCarriesNeitherEmbeddedPreviewNorLocation(): void
    {
        // Voraussetzung: Die Vorlage hat beides.
        self::assertNotFalse(exif_thumbnail(self::SOURCE));
        self::assertArrayHasKey('GPS', (array) exif_read_data(self::SOURCE, null, true));

        $image = (new Imagine())->open(self::SOURCE);
        $width = $image->getSize()->getWidth();
        $height = $image->getSize()->getHeight();

        $storage = new class($image) implements PhotoStorageInterface {
            public function __construct(private readonly ImageInterface $image)
            {
            }

            public function exists(ManipulateablePhotoInterface $photo): bool
            {
                return true;
            }

            public function open(ManipulateablePhotoInterface $photo): ImageInterface
            {
                return $this->image;
            }

            public function save(ManipulateablePhotoInterface $photo, ImageInterface $image): string
            {
                return 'censored.jpg';
            }
        };

        $manipulator = new PhotoManipulator($this->createStub(ManagerRegistry::class), $storage);
        $manipulator->open($this->createStub(ManipulateablePhotoInterface::class));
        $manipulator->censor([['x' => 100, 'y' => 100, 'width' => 300, 'height' => 200]], $width);

        $this->file = sprintf('%s/cm-censored-%s.jpg', sys_get_temp_dir(), bin2hex(random_bytes(6)));
        file_put_contents($this->file, $image->get('jpeg'));

        self::assertFalse(@exif_thumbnail($this->file), 'Das eingebettete Vorschaubild ist noch da.');

        $exif = @exif_read_data($this->file, null, true);
        self::assertArrayNotHasKey('GPS', \is_array($exif) ? $exif : []);

        // Das Bild selbst ist unveraendert gross und weiter ein JPEG.
        $size = getimagesize($this->file);
        self::assertIsArray($size);
        self::assertSame([$width, $height, IMAGETYPE_JPEG], [$size[0], $size[1], $size[2]]);
    }

    /**
     * Kleine Originale liefert Liip samt Drehkennung aus, der Browser zeigt
     * sie aufrecht. Die Kennung muss das Zensieren ueberstehen, sonst liegt
     * das Foto danach auf der Seite — aber nur sie, kein weiterer Eintrag.
     *
     * @param 3|6|8 $orientation
     */
    #[DataProvider('orientations')]
    public function testCensoredFileKeepsNothingButTheOrientation(int $orientation): void
    {
        $source = new \Imagick();
        $source->newImage(120, 80, 'white');
        $source->setImageFormat('jpeg');
        $source->setImageProfile('exif', self::exifWithOrientationAndCopyright($orientation));
        // ImageMagick gleicht den Eintrag beim Schreiben mit dem eigenen Wert ab.
        $source->setImageOrientation($orientation);

        $image = (new Imagine())->load($source->getImageBlob());

        $this->file = sprintf('%s/cm-censored-%s.jpg', sys_get_temp_dir(), bin2hex(random_bytes(6)));
        file_put_contents($this->file, $image->get('jpeg'));
        $before = exif_read_data($this->file, null, true);
        self::assertIsArray($before);
        self::assertSame($orientation, $before['IFD0']['Orientation'] ?? null, 'Voraussetzung: Die Vorlage traegt die Kennung.');
        self::assertSame('secret', $before['IFD0']['Copyright'] ?? null);

        $this->censorImage($image, [['x' => 10, 'y' => 10, 'width' => 40, 'height' => 30]], 120);
        file_put_contents($this->file, $image->get('jpeg'));

        $after = exif_read_data($this->file, null, true);
        self::assertIsArray($after);
        self::assertSame($orientation, $after['IFD0']['Orientation'] ?? null);
        self::assertSame(['Orientation'], array_values(array_diff(array_keys($after['IFD0']), ['Exif_IFD_Pointer'])), 'Ausser der Drehkennung steht nichts mehr im Bild.');
        self::assertSame([], array_values(array_diff(array_keys($after), ['FILE', 'COMPUTED', 'IFD0'])));

        $size = getimagesize($this->file);
        self::assertIsArray($size);
        self::assertSame([120, 80], [$size[0], $size[1]], 'Die Bildpunkte bleiben ungedreht.');
    }

    /** @return iterable<string, array{3|6|8}> */
    public static function orientations(): iterable
    {
        yield 'rechts gedreht' => [6];
        yield 'links gedreht' => [8];
        yield 'auf dem Kopf' => [3];
    }

    public function testCensoredFileWithoutOrientationCarriesNoExifAtAll(): void
    {
        $source = new \Imagick();
        $source->newImage(120, 80, 'white');
        $source->setImageFormat('jpeg');

        $image = (new Imagine())->load($source->getImageBlob());
        $this->censorImage($image, [['x' => 10, 'y' => 10, 'width' => 40, 'height' => 30]], 120);

        $this->file = sprintf('%s/cm-censored-%s.jpg', sys_get_temp_dir(), bin2hex(random_bytes(6)));
        file_put_contents($this->file, $image->get('jpeg'));

        $exif = @exif_read_data($this->file, null, true);
        self::assertArrayNotHasKey('IFD0', \is_array($exif) ? $exif : []);
    }

    /** Ein EXIF-Block mit Drehkennung und einem zweiten Eintrag, der verschwinden muss. */
    private static function exifWithOrientationAndCopyright(int $orientation): string
    {
        $text = "secret\0";

        return "Exif\0\0II*\0" . pack('V', 8) . pack('v', 2)
            . pack('vvVvv', 0x0112, 3, 1, $orientation, 0)
            . pack('vvVV', 0x8298, 2, \strlen($text), 8 + 2 + 24 + 4)
            . pack('V', 0)
            . $text;
    }

    /**
     * @param list<array{x: int, y: int, width: int, height: int}> $areas
     */
    private function censorImage(ImageInterface $image, array $areas, int $displayWidth): void
    {
        $storage = new class($image) implements PhotoStorageInterface {
            public function __construct(private readonly ImageInterface $image)
            {
            }

            public function exists(ManipulateablePhotoInterface $photo): bool
            {
                return true;
            }

            public function open(ManipulateablePhotoInterface $photo): ImageInterface
            {
                return $this->image;
            }

            public function save(ManipulateablePhotoInterface $photo, ImageInterface $image): string
            {
                return 'censored.jpg';
            }
        };

        $manipulator = new PhotoManipulator($this->createStub(ManagerRegistry::class), $storage);
        $manipulator->open($this->createStub(ManipulateablePhotoInterface::class));
        $manipulator->censor($areas, $displayWidth);
    }
}
