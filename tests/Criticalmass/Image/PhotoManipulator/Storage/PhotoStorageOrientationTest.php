<?php declare(strict_types=1);

namespace Tests\Criticalmass\Image\PhotoManipulator\Storage;

use App\Criticalmass\Image\PhotoManipulator\Cache\PhotoCacheInterface;
use App\Criticalmass\Image\PhotoManipulator\CensorAreaOutsideImageException;
use App\Criticalmass\Image\PhotoManipulator\PhotoManipulator;
use App\Criticalmass\Image\PhotoManipulator\Storage\PhotoStorage;
use App\Criticalmass\Image\PhotoUpdate\LockedPhotoUpdater;
use App\Entity\Photo;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Imagine\Imagick\Imagine;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem as SymfonyFilesystem;
use Tests\Criticalmass\Image\Orientation\OrientedJpeg;
use Vich\UploaderBundle\Storage\StorageInterface;
use Vich\UploaderBundle\Templating\Helper\UploaderHelper;

/** Gedreht und zensiert wird, was die Seite zeigt: das aufrechte Bild. */
#[RequiresPhpExtension('imagick')]
#[RequiresPhpExtension('exif')]
final class PhotoStorageOrientationTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sprintf('%s/cm-photo-orientation-%s', sys_get_temp_dir(), bin2hex(random_bytes(6)));
        mkdir($this->directory, 0777, true);
    }

    protected function tearDown(): void
    {
        (new SymfonyFilesystem())->remove($this->directory);
    }

    #[DataProvider('sources')]
    public function testCensoredAreaLiesWhereItWasDrawn(string $source, ?string $backupName): void
    {
        $photo = $this->photo($source, $backupName);

        // Oben links im aufrechten Bild, ueber die Grenze von Rot zu Blau.
        $name = $this->manipulator()->open($photo)->censor([['x' => 0, 'y' => 50, 'width' => 20, 'height' => 20]], OrientedJpeg::WIDTH, OrientedJpeg::HEIGHT)->save();
        $result = (string) file_get_contents($this->directory . '/' . $name);

        self::assertSame([OrientedJpeg::WIDTH, OrientedJpeg::HEIGHT, 'red', 'blue', 'lime'], OrientedJpeg::describe($result));
        self::assertSame(1, OrientedJpeg::orientationOf($result));

        $image = new \Imagick();
        $image->readImageBlob($result);
        $censored = $image->getImagePixelColor(10, 60)->getColor();
        self::assertGreaterThan(60, $censored['r'], 'Rot und Blau sind in der Flaeche gemischt.');
        self::assertGreaterThan(60, $censored['b'], 'Rot und Blau sind in der Flaeche gemischt.');
        $untouched = $image->getImagePixelColor(70, 50)->getColor();
        self::assertLessThan(60, $untouched['b'], 'Ausserhalb der Flaeche bleibt das Bild, wie es ist.');

        self::assertSame($source, file_get_contents($this->directory . '/' . $photo->getBackupName()), 'Die Sicherung behaelt das unveraenderte Bild.');
    }

    /** Die schiefe Fassung von frueher: Ihre Koordinaten traefen im aufrechten Bild die falsche Stelle. */
    public function testAreasDrawnOnARenditionOfAnotherShapeAreRefused(): void
    {
        $manipulator = $this->manipulator()->open($this->photo(OrientedJpeg::create(6), null));

        $this->expectException(CensorAreaOutsideImageException::class);
        $manipulator->censor([['x' => 0, 'y' => 0, 'width' => 20, 'height' => 20]], OrientedJpeg::HEIGHT, OrientedJpeg::WIDTH);
    }

    public function testARoundedRenditionHeightIsAccepted(): void
    {
        $manipulator = $this->manipulator()->open($this->photo(OrientedJpeg::create(6), null));

        $manipulator->censor([['x' => 0, 'y' => 0, 'width' => 10, 'height' => 10]], 53, 79);
        $manipulator->censor([['x' => 0, 'y' => 0, 'width' => 10, 'height' => 10]], 53, 80);

        $this->addToAssertionCount(2);
    }

    public function testTheRoundedWidthOfANarrowPhotoIsAccepted(): void
    {
        $source = new \Imagick();
        $source->newImage(700, 4990, 'white');
        $source->setImageFormat('jpeg');
        $manipulator = $this->manipulator()->open($this->photo($source->getImageBlob(), null));

        $manipulator->censor([['x' => 0, 'y' => 0, 'width' => 20, 'height' => 20]], 224, 1600);

        $this->addToAssertionCount(1);
    }

    #[DataProvider('sources')]
    public function testRotatingStartsFromTheUprightImage(string $source, ?string $backupName): void
    {
        $photo = $this->photo($source, $backupName);

        $name = $this->manipulator()->open($photo)->rotate(90)->save();
        $result = (string) file_get_contents($this->directory . '/' . $name);

        // Im Uhrzeigersinn: Das Rote von oben liegt danach rechts.
        [$width, $height] = OrientedJpeg::describe($result);
        self::assertSame([OrientedJpeg::HEIGHT, OrientedJpeg::WIDTH], [$width, $height]);
        self::assertSame(1, OrientedJpeg::orientationOf($result));

        $image = new \Imagick();
        $image->readImageBlob($result);
        self::assertGreaterThan(200, $image->getImagePixelColor(100, 40)->getColor()['r']);
        self::assertTrue($photo->isEdited());
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function sources(): iterable
    {
        foreach ([1, 3, 6, 8] as $orientation) {
            yield 'unbearbeitet, Kennung ' . $orientation => [OrientedJpeg::create($orientation), null];
            yield 'schon bearbeitet, Kennung ' . $orientation => [OrientedJpeg::createWithStaleOrientation($orientation), 'photo-backup.jpg'];
        }
    }

    private function photo(string $content, ?string $backupName): Photo
    {
        file_put_contents($this->directory . '/photo.jpg', $content);

        $photo = new Photo();
        $photo->setImageName('photo.jpg');
        $photo->setBackupName($backupName);

        return $photo;
    }

    private function manipulator(): PhotoManipulator
    {
        $storage = $this->createStub(StorageInterface::class);
        $storage->method('resolveUri')->willReturnCallback(static fn (Photo $photo): string => '/photos/' . $photo->getImageName());

        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($this->createStub(ObjectManager::class));

        $photoUpdater = $this->createStub(LockedPhotoUpdater::class);
        $photoUpdater->method('update')->willReturnCallback(static fn (Photo $photo, callable $change): mixed => $change($photo));

        return new PhotoManipulator($registry, new PhotoStorage(
            new UploaderHelper($storage),
            $this->createStub(PhotoCacheInterface::class),
            $registry,
            new Filesystem(new LocalFilesystemAdapter($this->directory)),
            new Imagine(),
            $photoUpdater,
        ));
    }
}
