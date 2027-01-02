<?php declare(strict_types=1);

namespace App\Criticalmass\Upload\Handler;

use App\Criticalmass\Image\Guard\ImageBombGuard;
use App\Criticalmass\Image\Guard\UnsafeImageException;
use App\Criticalmass\PhotoImport\PhotoCandidate\PhotoCandidateFactory;
use App\Criticalmass\Upload\UploadCandidateStore;
use App\Criticalmass\Upload\UploadResult;
use App\Entity\PhotoImportCandidate;
use App\Entity\User;
use App\Repository\PhotoImportCandidateRepository;
use Doctrine\Persistence\ManagerRegistry;
use League\Flysystem\FilesystemOperator;

/**
 * Stages a single uploaded image: parse it into a photo candidate (HEIC normalised
 * to JPEG, EXIF date/GPS extracted), store the staged bytes and park the candidate.
 *
 * Unlike tracks, photos are not matched to a ride here — matching happens per gallery
 * on the review page, where all photos sharing a capture date are grouped together.
 */
class PhotoUploadHandler
{
    public function __construct(
        private readonly PhotoCandidateFactory $candidateFactory,
        private readonly FilesystemOperator $photoCandidateFilesystem,
        private readonly PhotoImportCandidateRepository $candidateRepository,
        private readonly ManagerRegistry $registry,
        private readonly UploadCandidateStore $candidateStore,
        private readonly ImageBombGuard $imageGuard = new ImageBombGuard(),
    ) {
    }

    /**
     * @throws \RuntimeException if the image format is unsupported or cannot be read/converted
     */
    public function handle(string $filePath, string $originalName, User $user): UploadResult
    {
        $parsed = $this->candidateFactory->createFromUpload($filePath, $originalName, $user);

        // The factory normalises by extension; make sure what we stage is actually a
        // raster image within the size and frame limits (finding G2/G10): the review
        // preview and later the Liip renditions decode it.
        try {
            $this->imageGuard->inspect($parsed->getImageBytes());
        } catch (UnsafeImageException $exception) {
            throw new \RuntimeException($exception->getMessage(), 0, $exception);
        }

        $candidate = $parsed->getCandidate();
        $fileHash = (string) $candidate->getFileHash();

        if (null !== $this->candidateRepository->findOneByUserAndFileHash($user, $fileHash)) {
            return new UploadResult(UploadResult::KIND_PHOTO, UploadResult::STATUS_DUPLICATE, 'Dieses Bild hast du bereits hochgeladen.');
        }

        $path = (string) $candidate->getStagedFilename();

        $this->candidateStore->store(
            $this->photoCandidateFilesystem,
            $path,
            $parsed->getImageBytes(),
            $candidate,
            // Nicht das eigene Repository: Nach einem Fehlschlag gibt es einen neuen EntityManager.
            fn (): bool => null !== $this->registry->getRepository(PhotoImportCandidate::class)->findOneBy(['stagedFilename' => $path]),
        );

        return new UploadResult(UploadResult::KIND_PHOTO, UploadResult::STATUS_STAGED, 'Bild gespeichert — du kannst es gleich einer Tour zuordnen.', strlen($parsed->getImageBytes()));
    }
}
