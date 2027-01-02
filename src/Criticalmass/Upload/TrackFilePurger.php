<?php declare(strict_types=1);

namespace App\Criticalmass\Upload;

use App\Criticalmass\TrackAnalysis\TrackAnalysisProvider;
use App\Entity\Track;
use App\Repository\TrackRepository;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use Psr\Log\LoggerInterface;

/**
 * Loescht Datei und Streckenverlauf eines entfernten Tracks endgueltig, sobald die Frist
 * abgelaufen ist (#1713). Die Zeile bleibt mit Laenge, Zeiten und Tour als geloescht stehen.
 */
class TrackFilePurger
{
    public function __construct(
        private readonly FilesystemOperator $trackFilesystem,
        private readonly TrackRepository $trackRepository,
        private readonly TrackAnalysisProvider $trackAnalysisProvider,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Liess sich die Datei nicht loeschen, bleibt der Track unerledigt und kommt beim
     * naechsten Lauf wieder dran.
     *
     * @return int|null Anzahl geloeschter Dateien, null: unvollstaendig
     *
     * @throws \LogicException wenn der Track noch sichtbar ist
     */
    public function purgeExpired(Track $track): ?int
    {
        if ($track->getEnabled() && !$track->getDeleted()) {
            throw new \LogicException('Only removed tracks can be purged.');
        }

        // Vor der Datei: Der Punktindex findet sich nur ueber sie.
        $this->trackAnalysisProvider->forget((int) $track->getId(), $track->getUpdatedAt(), $track->getStartPoint(), $track->getEndPoint(), $track->getTrackFilename());

        try {
            $removed = $this->removeFile($track);
        } catch (\Throwable $exception) {
            $this->logger->error('Track file could not be removed', ['track' => $track->getId(), 'exception' => $exception::class]);

            return null;
        }

        $track->clearRecording();
        $this->entityManager->flush();

        return $removed;
    }

    private function removeFile(Track $track): int
    {
        $filename = (string) $track->getTrackFilename();

        // Nur ein schlichter Dateiname; der Speicher enthaelt auch die offenen Uploads.
        if ('' === $filename || basename($filename) !== $filename) {
            return 0;
        }

        if ($this->trackRepository->isTrackFileUsedByOtherTracks($track) || !$this->trackFilesystem->fileExists($filename)) {
            return 0;
        }

        $this->trackFilesystem->delete($filename);

        return 1;
    }
}
