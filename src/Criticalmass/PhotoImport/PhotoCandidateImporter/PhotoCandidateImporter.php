<?php declare(strict_types=1);

namespace App\Criticalmass\PhotoImport\PhotoCandidateImporter;

use App\Criticalmass\UploadFaker\UploadFakerInterface;
use App\Entity\Photo;
use App\Entity\PhotoImportCandidate;
use App\Entity\Ride;
use App\Event\Photo\PhotoUploadedEvent;
use App\Repository\PhotoImportCandidateRepository;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use League\Flysystem\FilesystemOperator;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Vich\UploaderBundle\Handler\UploadHandlerInterface;

/**
 * Converts a confirmed gallery of photo candidates into Photos. Each candidate's
 * staged file (already a normalised, EXIF-carrying image) is injected via
 * UploadFaker and the PhotoUploadedEvent runs the usual enrichment — EXIF date and
 * GPS/track geolocation — exactly as a regular photo upload would. This mirrors
 * FileTrackImporter on the track side: one transaction per photo, the staged file is
 * deleted only after the commit.
 */
class PhotoCandidateImporter implements PhotoCandidateImporterInterface
{
    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly UploadFakerInterface $uploadFaker,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly FilesystemOperator $photoCandidateFilesystem,
        private readonly UploadHandlerInterface $uploadHandler,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function importGallery(array $candidates, Ride $ride): array
    {
        $photos = [];

        foreach ($candidates as $candidate) {
            $photo = $this->importCandidate($candidate, $ride);

            if ($photo !== null) {
                $photos[] = $photo;
            }
        }

        return $photos;
    }

    /**
     * @return Photo|null null, wenn es Kandidat oder Datei nicht mehr gibt
     */
    private function importCandidate(PhotoImportCandidate $candidate, Ride $ride): ?Photo
    {
        $storagePath = $candidate->getStagedFilename();

        if ($storagePath === null) {
            return null;
        }

        $photo = new Photo();

        /** @var EntityManagerInterface $manager */
        $manager = $this->registry->getManager();

        try {
            $imported = $manager->wrapInTransaction(fn (EntityManagerInterface $manager): bool => $this->import($manager, $candidate, $ride, $storagePath, $photo));
        } catch (\Throwable $exception) {
            // Der EntityManager ist jetzt geschlossen, und Vich hat die Datei schon abgelegt.
            $this->registry->resetManager();
            $this->removeStoredPhotoFile($photo);

            // PostgreSQL nennt in der Meldung ganze Zeilen, also auch Koordinaten.
            throw $exception instanceof DriverException
                ? new \RuntimeException(sprintf('The photo import failed: %s (SQLSTATE %s).', $exception::class, $exception->getSQLState() ?? 'unknown'))
                : new \RuntimeException(sprintf('The photo import failed: %s', $exception->getMessage()), 0, $exception);
        }

        if (!$imported) {
            return null;
        }

        $this->deleteStagedFile($storagePath);

        return $photo;
    }

    private function import(EntityManagerInterface $manager, PhotoImportCandidate $candidate, Ride $ride, string $storagePath, Photo $photo): bool
    {
        // Doppelklick oder zweiter Tab: Die wartende Anfrage findet die Zeile nicht mehr vor.
        if (!$this->candidateRepository()->lockCandidate($candidate) || !$this->photoCandidateFilesystem->fileExists($storagePath)) {
            return false;
        }

        $photo
            ->setUser($candidate->getUser())
            ->setRide($ride)
            ->setCity($ride->getCity());

        $tmpFilename = $this->uploadFaker->fakeUpload(
            $photo,
            'imageFile',
            $this->photoCandidateFilesystem->read($storagePath),
            $this->uploadName($candidate),
        );

        try {
            $manager->persist($photo);

            // flush=true plus the temp filename lets the subscriber read EXIF from the
            // freshly injected file and geolocate against the ride's track.
            $this->eventDispatcher->dispatch(new PhotoUploadedEvent($photo, true, $tmpFilename), PhotoUploadedEvent::NAME);
        } finally {
            $this->uploadFaker->discard($tmpFilename);
        }

        $manager->remove($candidate);
        $manager->flush();

        return true;
    }

    /**
     * Reißt die Verbindung beim COMMIT ab, kann das Foto trotzdem gespeichert sein. Deshalb
     * fällt die Datei nur, wenn sicher keine Zeile auf sie zeigt.
     */
    private function removeStoredPhotoFile(Photo $photo): void
    {
        $filename = $photo->getImageName();

        if (null === $filename) {
            return;
        }

        try {
            if (null === $this->registry->getRepository(Photo::class)->findOneBy(['imageName' => $filename])) {
                $this->uploadHandler->remove($photo, 'imageFile');
            }
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not clean up the photo file of a failed import', ['filename' => $filename, 'exception' => $exception::class]);
        }
    }

    /**
     * Das Foto ist hier schon gespeichert, ein Fehler darf den Import nicht mehr scheitern
     * lassen. Bleibt die Datei liegen, räumt PurgePhotoImportCandidatesCommand sie weg.
     */
    private function deleteStagedFile(string $storagePath): void
    {
        try {
            if (0 === $this->candidateRepository()->count(['stagedFilename' => $storagePath])) {
                $this->photoCandidateFilesystem->delete($storagePath);
            }
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not delete the file of an imported photo candidate', ['filename' => $storagePath, 'exception' => $exception::class]);
        }
    }

    private function candidateRepository(): PhotoImportCandidateRepository
    {
        /** @var PhotoImportCandidateRepository $repository */
        $repository = $this->registry->getRepository(PhotoImportCandidate::class);

        return $repository;
    }

    /**
     * A client filename carrying the *normalised* extension, so Vich stores the
     * file under the format it actually contains (HEIC originals are JPEG by now).
     */
    private function uploadName(PhotoImportCandidate $candidate): string
    {
        $extension = pathinfo((string) $candidate->getStagedFilename(), PATHINFO_EXTENSION);
        $baseName = pathinfo((string) $candidate->getOriginalName(), PATHINFO_FILENAME);

        if ($baseName === '') {
            $baseName = (string) $candidate->getFileHash();
        }

        return sprintf('%s.%s', $baseName, $extension);
    }
}
