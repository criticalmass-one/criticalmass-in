<?php declare(strict_types=1);

namespace Tests\Criticalmass\Image\PhotoManipulator\Storage;

use App\Criticalmass\Image\PhotoManipulator\Cache\PhotoCacheInterface;
use App\Criticalmass\Image\PhotoManipulator\PhotoInterface\ManipulateablePhotoInterface;
use App\Criticalmass\Image\PhotoManipulator\Storage\PhotoStorage;
use App\Entity\Photo;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Imagine\Image\ImageInterface;
use Imagine\Image\ImagineInterface;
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
        self::assertSame([
            'clear:original.jpg',
            'flush',
            'write:' . $photo->getImageName(),
            'recache:' . $photo->getImageName(),
            // Nach dem Flush lehnt die Zugriffspruefung den alten Namen ab;
            // ein zweites Loeschen raeumt Fassungen weg, die ein laufender
            // Resolve-Aufruf zwischen erstem Loeschen und Flush abgelegt hat.
            'clearPath:/original.jpg',
        ], $events);
    }

    /**
     * Nachgestellt: Ein Resolve-Aufruf auf den alten Namen hat die Pruefung
     * vor dem Flush bestanden und legt seine Fassung des Originals erst nach
     * dem ersten Loeschen ab. Nach save() darf sie nicht mehr da sein.
     */
    public function testRenditionStoredBetweenClearAndFlushIsRemoved(): void
    {
        $photo = new Photo();
        $photo->setImageName('original.jpg');

        $events = [];
        $cached = [];
        $storage = $this->createStorage($events, $cached, onFlush: static function () use (&$cached): void {
            $cached['/original.jpg'] = true;
        });

        $storage->save($photo, $this->image());

        self::assertArrayNotHasKey('/original.jpg', $cached);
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
        self::assertNotContains('flush', $events);
    }

    /**
     * @param list<string>        $events
     * @param array<string, bool> $cached
     */
    private function createStorage(array &$events, array &$cached = [], ?\Closure $onFlush = null): PhotoStorage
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
        $cache->method('clearCachedPath')->willReturnCallback(function (string $path) use (&$events, &$cached, $cache) {
            $events[] = 'clearPath:' . $path;
            unset($cached[$path]);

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
        $manager = $this->createMock(ObjectManager::class);
        $manager->method('flush')->willReturnCallback(function () use (&$events, $onFlush): void {
            $events[] = 'flush';

            if (null !== $onFlush) {
                $onFlush();
            }
        });
        $registry->method('getManager')->willReturn($manager);

        return new PhotoStorage(new UploaderHelper($vichStorage), $cache, $registry, $filesystem, $this->createStub(ImagineInterface::class));
    }

    private function image(): ImageInterface
    {
        $image = $this->createMock(ImageInterface::class);
        $image->method('get')->willReturn('jpeg-bytes');

        return $image;
    }
}
