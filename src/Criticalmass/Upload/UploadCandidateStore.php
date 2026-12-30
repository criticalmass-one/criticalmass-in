<?php declare(strict_types=1);

namespace App\Criticalmass\Upload;

use App\Entity\PhotoImportCandidate;
use App\Entity\TrackImportCandidate;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\Persistence\ManagerRegistry;
use League\Flysystem\FilesystemOperator;
use Psr\Log\LoggerInterface;

/**
 * Legt Datei und Datensatz eines hochgeladenen Kandidaten zusammen ab: Lässt sich der
 * Datensatz nicht speichern, bleibt auch die Datei nicht liegen.
 */
class UploadCandidateStore
{
    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param \Closure(): bool $isReferenced zeigt eine gespeicherte Zeile auf die Datei?
     *
     * @throws \RuntimeException mit einer Meldung für die Oberfläche
     */
    public function store(FilesystemOperator $filesystem, string $path, string $content, PhotoImportCandidate|TrackImportCandidate $candidate, \Closure $isReferenced): void
    {
        try {
            $filesystem->write($path, $content);

            $manager = $this->registry->getManager();
            $manager->persist($candidate);
            $manager->flush();
        } catch (\Throwable $exception) {
            // PostgreSQL nennt in der Meldung ganze Zeilen, also auch Koordinaten.
            $this->logger->error('Could not store an upload candidate', [
                'exception' => $exception::class,
                'sqlstate' => $exception instanceof DriverException ? $exception->getSQLState() : null,
            ]);

            // Nach einem gescheiterten Flush ist der EntityManager geschlossen.
            $this->registry->resetManager();
            $this->removeFile($filesystem, $path, $isReferenced);

            throw new \RuntimeException('Die Datei konnte nicht gespeichert werden.');
        }
    }

    /**
     * Dieselbe Datei kann eine zweite Anfrage gerade gespeichert haben, oder die Verbindung
     * riss erst beim COMMIT ab. Entfernt wird deshalb nur, worauf sicher keine Zeile zeigt.
     *
     * @param \Closure(): bool $isReferenced
     */
    private function removeFile(FilesystemOperator $filesystem, string $path, \Closure $isReferenced): void
    {
        try {
            if (!$isReferenced() && $filesystem->fileExists($path)) {
                $filesystem->delete($path);
            }
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not clean up the file of a failed upload', ['filename' => $path, 'exception' => $exception::class]);
        }
    }
}
