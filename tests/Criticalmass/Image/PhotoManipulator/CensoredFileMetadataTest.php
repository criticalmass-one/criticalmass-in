<?php declare(strict_types=1);

namespace Tests\Criticalmass\Image\PhotoManipulator;

use App\Criticalmass\Image\PhotoManipulator\PhotoInterface\ManipulateablePhotoInterface;
use App\Criticalmass\Image\PhotoManipulator\PhotoManipulator;
use App\Criticalmass\Image\PhotoManipulator\Storage\PhotoStorageInterface;
use Doctrine\Persistence\ManagerRegistry;
use Imagine\Image\ImageInterface;
use Imagine\Imagick\Imagine;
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
