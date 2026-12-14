<?php declare(strict_types=1);

namespace App\Criticalmass\PhotoImport\Review;

use App\Criticalmass\PhotoImport\PhotoCandidateImporter\PhotoCandidateImporterInterface;
use App\Entity\User;
use Psr\Log\LoggerInterface;

/**
 * Übernimmt nach einem Upload-Stapel alle Galerien, deren Tour ohne Rückfrage feststeht.
 *
 * Das läuft bewusst erst am Ende des Stapels und nicht je Foto: Zugeordnet wird die Galerie
 * eines Tages als Ganzes, und der eigene Track desselben Stapels — eines der Signale — ist
 * dann schon an seiner Tour.
 */
class GalleryAutoAssigner
{
    public function __construct(
        private readonly UploadReviewAssembler $assembler,
        private readonly PhotoCandidateImporterInterface $importer,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return list<AssignedGallery>
     */
    public function assign(User $user): array
    {
        $assigned = [];

        foreach ($this->assembler->photoGalleries($user) as $gallery) {
            if (!$gallery->confident || null === $gallery->suggestedRide) {
                continue;
            }

            try {
                $photos = $this->importer->importGallery($gallery->candidates, $gallery->suggestedRide);
            } catch (\RuntimeException $exception) {
                // Eine kaputte Galerie darf die anderen nicht aufhalten; sie bleibt zur Prüfung.
                $this->logger->error('Gallery auto-assign failed', ['galleryKey' => $gallery->key, 'exception' => $exception]);

                continue;
            }

            if ([] !== $photos) {
                $assigned[] = new AssignedGallery($gallery->suggestedRide, count($photos));
            }
        }

        return $assigned;
    }
}
