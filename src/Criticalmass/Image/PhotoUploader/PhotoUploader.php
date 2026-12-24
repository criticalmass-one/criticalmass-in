<?php declare(strict_types=1);

namespace App\Criticalmass\Image\PhotoUploader;

use App\Criticalmass\Image\Guard\ImageBombGuard;
use App\Criticalmass\Image\Guard\UnsafeImageException;
use App\Criticalmass\UploadFaker\UploadFakerInterface;
use App\Entity\Photo;
use App\Entity\Ride;
use App\Entity\Track;
use App\Entity\User;
use App\Event\Photo\PhotoUploadedEvent;
use DirectoryIterator;
use Doctrine\Persistence\ManagerRegistry;
use League\Flysystem\Filesystem;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class PhotoUploader implements PhotoUploaderInterface
{
    private User $user;
    private Ride $ride;
    private array $addedPhotoList = [];

    public function __construct(
        private readonly ManagerRegistry $doctrine,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly UploadFakerInterface $uploadFaker,
        private readonly ImageBombGuard $imageGuard = new ImageBombGuard(),
    )
    {

    }

    public function setUser(User $user): PhotoUploaderInterface
    {
        $this->user = $user;

        return $this;
    }

    public function setRide(Ride $ride): PhotoUploaderInterface
    {
        $this->ride = $ride;

        return $this;
    }

    /** @deprecated  */
    public function setTrack(?Track $track = null): PhotoUploaderInterface
    {
        return $this;
    }

    public function addFile(string $filename): PhotoUploaderInterface
    {
        $this->createPhotoEntity($filename);

        $this->doctrine->getManager()->flush();

        return $this;
    }

    public function addUploadedFile(UploadedFile $uploadedFile): PhotoUploaderInterface
    {
        $this->createUploadedPhotoEntity($uploadedFile);

        $this->doctrine->getManager()->flush();

        return $this;
    }

    public function addDirectory(string $directoryName): PhotoUploaderInterface
    {
        $dir = new DirectoryIterator($directoryName);

        foreach ($dir as $fileinfo) {
            if (!$fileinfo->isDot()) {
                $this->addFile($fileinfo->getPathname());
            }
        }

        $this->doctrine->getManager()->flush();

        return $this;
    }

    public function getAddedPhotoList(): array
    {
        return $this->addedPhotoList;
    }

    protected function isAllowedMimeType(UploadedFile $uploadedFile): bool
    {
        $allowedMimeTypes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

        return in_array($uploadedFile->getMimeType(), $allowedMimeTypes, true);
    }

    protected function createUploadedPhotoEntity(UploadedFile $uploadedFile): Photo
    {
        if (!$this->isAllowedMimeType($uploadedFile)) {
            throw new \InvalidArgumentException(sprintf('File type "%s" is not allowed. Only JPEG, PNG, GIF, and WebP images are accepted.', $uploadedFile->getMimeType()));
        }

        // Dieser Weg laeuft ohne Validator: Abmessungen und Einzelbilder hier pruefen,
        // bevor die Datei gespeichert und spaeter von Liip berechnet wird (Fund G2).
        try {
            $this->imageGuard->inspectFile($uploadedFile->getPathname());
        } catch (UnsafeImageException $exception) {
            throw new \InvalidArgumentException($exception->getMessage(), 0, $exception);
        }

        $photo = new Photo();

        $photo
            ->setUser($this->user)
            ->setRide($this->ride)
            ->setCity($this->ride->getCity())
            ->setImageFile($uploadedFile);

        $this->doctrine->getManager()->persist($photo);

        $this->eventDispatcher->dispatch(new PhotoUploadedEvent($photo, true, $uploadedFile->getRealPath()), PhotoUploadedEvent::NAME);

        $this->addedPhotoList[] = $photo;

        return $photo;
    }

    protected function createPhotoEntity(string $sourceFilename): Photo
    {
        $photo = new Photo();

        $photo
            ->setUser($this->user)
            ->setRide($this->ride)
            ->setCity($this->ride->getCity());

        $tmpFilename = $this->uploadFaker->fakeUpload($photo, 'imageFile', file_get_contents($sourceFilename), $this->extractFilename($sourceFilename));

        try {
            $this->doctrine->getManager()->persist($photo);

            $this->eventDispatcher->dispatch(new PhotoUploadedEvent($photo, true, $tmpFilename), PhotoUploadedEvent::NAME);
        } finally {
            $this->uploadFaker->discard($tmpFilename);
        }

        $this->addedPhotoList[] = $photo;

        return $photo;
    }

    protected function extractFilename(string $sourceFilename): string
    {
        $filenameParts = explode('/', $sourceFilename);

        return array_pop($filenameParts);
    }
}
