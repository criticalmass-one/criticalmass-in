<?php declare(strict_types=1);

namespace App\Criticalmass\Image\PhotoManipulator;

use App\Criticalmass\Image\PhotoManipulator\PhotoInterface\ManipulateablePhotoInterface;
use App\Criticalmass\Image\PhotoManipulator\Storage\PhotoStorageInterface;
use App\Entity\Photo;
use Imagine\Image\ImageInterface;
use Imagine\Image\ImagineInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;

abstract class AbstractPhotoManipulator implements PhotoManipulatorInterface
{
    private const float LOCK_WAIT_SECONDS = 10.0;

    private const float LOCK_TTL = 120.0;

    private const int LOCK_POLL_MICROSECONDS = 100_000;

    private ?SharedLockInterface $lock = null;

    /** @var ManipulateablePhotoInterface $photo */
    protected $photo;

    /** @var ImageInterface $image */
    protected $image;

    /** @var ImagineInterface $imagine */
    protected $imagine;

    /** @var ManagerRegistry $registry */
    protected $registry;

    /** @var PhotoStorageInterface $photoStorage */
    protected $photoStorage;

    public function __construct(
        ManagerRegistry $registry,
        PhotoStorageInterface $photoStorage,
        private readonly ?LockFactory $lockFactory = null,
        private readonly float $lockWaitSeconds = self::LOCK_WAIT_SECONDS,
    ) {
        $this->registry = $registry;
        $this->photoStorage = $photoStorage;
    }

    /**
     * Von open() bis save() bearbeitet nur eine Anfrage das Foto. Wer gewartet hat,
     * oeffnet das Bild der Anfrage davor, nicht den Stand, den er vorher gelesen hat.
     *
     * @throws PhotoBusyException wenn das Foto zu lange gesperrt bleibt
     */
    public function open(ManipulateablePhotoInterface $photo): PhotoManipulatorInterface
    {
        $this->close();
        $this->lock($photo);

        try {
            $manager = $this->registry->getManager();

            if ($manager instanceof EntityManagerInterface && $manager->contains($photo)) {
                $manager->refresh($photo);
            }

            $this->photo = $photo;
            $this->image = $this->photoStorage->open($photo);
        } catch (\Throwable $exception) {
            $this->close();

            throw $exception;
        }

        return $this;
    }

    public function save(): string
    {
        try {
            return $this->photoStorage->save($this->photo, $this->image);
        } finally {
            $this->close();
        }
    }

    public function close(): void
    {
        $this->lock?->release();
        $this->lock = null;
    }

    private function lock(ManipulateablePhotoInterface $photo): void
    {
        if (null === $this->lockFactory || !$photo instanceof Photo || null === $photo->getId()) {
            return;
        }

        $lock = $this->lockFactory->createLock('photo-edit-' . $photo->getId(), self::LOCK_TTL);
        $deadline = microtime(true) + $this->lockWaitSeconds;

        while (!$lock->acquire(false)) {
            if (microtime(true) >= $deadline) {
                throw new PhotoBusyException();
            }

            usleep(self::LOCK_POLL_MICROSECONDS);
        }

        $this->lock = $lock;
    }

    public function getPhoto(): ManipulateablePhotoInterface
    {
        return $this->photo;
    }
}
