<?php declare(strict_types=1);

namespace Tests\Criticalmass\Image\PhotoManipulator;

use App\Criticalmass\Image\PhotoManipulator\PhotoBusyException;
use App\Criticalmass\Image\PhotoManipulator\PhotoManipulator;
use App\Criticalmass\Image\PhotoManipulator\Storage\PhotoStorageInterface;
use App\Entity\Photo;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Tests\Support\EntityIdHelper;

/** Drehen und Zensieren desselben Fotos laufen nacheinander, je auf dem Bild der Bearbeitung davor. */
final class PhotoEditLockTest extends TestCase
{
    private LockFactory $locks;

    protected function setUp(): void
    {
        $this->locks = new LockFactory(new InMemoryStore());
    }

    public function testAPhotoBeingEditedStaysLockedUntilItIsSaved(): void
    {
        $first = $this->manipulator();
        $second = $this->manipulator();
        $photo = $this->photo(1);

        $first->open($photo);

        try {
            $second->open($photo);
            self::fail('Das Foto ist noch in Arbeit.');
        } catch (PhotoBusyException $exception) {
            self::assertSame(503, $exception->getStatusCode());
        }

        $second->open($this->photo(2));
        $first->save();
        $second->open($photo);
        $second->close();
        $first->open($photo);
    }

    public function testTheImageOfTheEditBeforeIsOpened(): void
    {
        $photo = $this->photo(1);
        $photo->setImageName('before.jpg');
        $opened = [];

        $storage = $this->createStub(PhotoStorageInterface::class);
        $storage->method('open')->willReturnCallback(function (Photo $photo) use (&$opened) {
            $opened[] = $photo->getImageName();

            return $this->createStub(\Imagine\Image\ImageInterface::class);
        });

        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('contains')->willReturn(true);
        $manager->method('refresh')->willReturnCallback(static function (Photo $photo): void {
            $photo->setImageName('censored.jpg');
        });

        $this->manipulator($storage, $manager)->open($photo);

        self::assertSame(['censored.jpg'], $opened);
    }

    public function testAFailedOpenReleasesThePhoto(): void
    {
        $storage = $this->createStub(PhotoStorageInterface::class);
        $storage->method('open')->willThrowException(new \RuntimeException('unreadable'));

        try {
            $this->manipulator($storage)->open($this->photo(1));
            self::fail('Der Fehler muss durchschlagen.');
        } catch (\RuntimeException) {
        }

        self::assertTrue($this->locks->createLock('photo-edit-1')->acquire(false));
    }

    private function manipulator(?PhotoStorageInterface $storage = null, ?EntityManagerInterface $manager = null): PhotoManipulator
    {
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($manager ?? $this->createStub(EntityManagerInterface::class));

        return new PhotoManipulator($registry, $storage ?? $this->createStub(PhotoStorageInterface::class), $this->locks, 0.05);
    }

    private function photo(int $id): Photo
    {
        $photo = new Photo();
        EntityIdHelper::setId($photo, $id);

        return $photo;
    }
}
