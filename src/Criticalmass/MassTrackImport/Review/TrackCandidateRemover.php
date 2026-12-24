<?php declare(strict_types=1);

namespace App\Criticalmass\MassTrackImport\Review;

use App\Entity\TrackImportCandidate;
use App\Repository\TrackImportCandidateRepository;
use Doctrine\Persistence\ManagerRegistry;
use League\Flysystem\FilesystemOperator;

/**
 * Verwirft eine hochgeladene, nicht übernommene Datei samt gespeicherter Kopie.
 * Ein Kandidat ist noch kein Track; hier geht nichts Veröffentlichtes verloren.
 */
class TrackCandidateRemover
{
    public function __construct(
        private readonly FilesystemOperator $trackFilesystem,
        private readonly ManagerRegistry $registry,
    ) {
    }

    public function remove(TrackImportCandidate $candidate, bool $flush = true): void
    {
        $storagePath = $candidate->getTrackFilename();

        /** @var TrackImportCandidateRepository $repository */
        $repository = $this->registry->getRepository(TrackImportCandidate::class);

        if (null !== $storagePath && !$repository->isTrackFileShared($candidate) && $this->trackFilesystem->fileExists($storagePath)) {
            $this->trackFilesystem->delete($storagePath);
        }

        $manager = $this->registry->getManager();
        $manager->remove($candidate);

        if ($flush) {
            $manager->flush();
        }
    }
}
