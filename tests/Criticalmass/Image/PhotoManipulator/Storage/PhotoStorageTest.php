<?php declare(strict_types=1);

namespace Tests\Criticalmass\Image\PhotoManipulator\Storage;

use App\Criticalmass\Image\PhotoManipulator\Cache\PhotoCacheInterface;
use App\Criticalmass\Image\PhotoManipulator\PhotoInterface\ManipulateablePhotoInterface;
use App\Criticalmass\Image\PhotoManipulator\Storage\PhotoStorage;
use App\Entity\Photo;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Imagine\Image\ImageInterface;
use League\Flysystem\FilesystemOperator;
use PHPUnit\Framework\TestCase;
use Vich\UploaderBundle\Storage\StorageInterface;
use Vich\UploaderBundle\Templating\Helper\UploaderHelper;

/**
 * Beim ersten Drehen oder Zensieren wird der bisherige Dateiname zur
 * Sicherung. Die Liip-Fassungen unter diesem Namen zeigen das unbearbeitete
 * Bild und liegen oeffentlich unter media/cache — sie muessen dabei weg (F2).
 */
class PhotoStorageTest extends TestCase
{
    public function testFirstManipulationClearsTheCacheOfTheFormerName(): void
    {
        $photo = new Photo();
        $photo->setImageName('original.jpg');

        $events = [];
        $storage = $this->createStorage($events);

        $storage->save($photo, $this->image());

        self::assertSame('original.jpg', $photo->getBackupName());
        self::assertNotSame('original.jpg', $photo->getImageName());
        self::assertSame(['clear:original.jpg', 'write:' . $photo->getImageName(), 'recache:' . $photo->getImageName()], $events);
    }

    public function testLaterManipulationWritesInPlace(): void
    {
        $photo = new Photo();
        $photo->setImageName('zensiert.jpg');
        $photo->setBackupName('original.jpg');

        $events = [];
        $this->createStorage($events)->save($photo, $this->image());

        self::assertSame('zensiert.jpg', $photo->getImageName());
        self::assertSame('original.jpg', $photo->getBackupName());
        self::assertSame(['write:zensiert.jpg', 'recache:zensiert.jpg'], $events);
    }

    /** @param list<string> $events */
    private function createStorage(array &$events): PhotoStorage
    {
        $vichStorage = $this->createMock(StorageInterface::class);
        $vichStorage->method('resolveUri')->willReturnCallback(
            static fn (ManipulateablePhotoInterface $photo): string => '/' . $photo->getImageName()
        );

        $cache = $this->createMock(PhotoCacheInterface::class);
        $cache->method('clearImageCache')->willReturnCallback(function (ManipulateablePhotoInterface $photo) use (&$events, $cache) {
            $events[] = 'clear:' . $photo->getImageName();

            return $cache;
        });
        $cache->method('recachePhoto')->willReturnCallback(function (ManipulateablePhotoInterface $photo) use (&$events, $cache) {
            $events[] = 'recache:' . $photo->getImageName();

            return $cache;
        });

        $filesystem = $this->createMock(FilesystemOperator::class);
        $filesystem->method('write')->willReturnCallback(function (string $path) use (&$events): void {
            $events[] = 'write:' . ltrim($path, '/');
        });

        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($this->createMock(ObjectManager::class));

        return new PhotoStorage(new UploaderHelper($vichStorage), $cache, $registry, $filesystem);
    }

    private function image(): ImageInterface
    {
        $image = $this->createMock(ImageInterface::class);
        $image->method('get')->willReturn('jpeg-bytes');

        return $image;
    }
}
