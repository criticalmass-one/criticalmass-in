<?php declare(strict_types=1);

namespace App\Criticalmass\MassTrackImport\FileTrackImporter;

use App\Criticalmass\MassTrackImport\ExistingTracks\ExistingTrackFinder;
use App\Criticalmass\MassTrackImport\UploadedTrackCandidate\TrackFileFormat;
use App\Event\Track\TrackHiddenEvent;
use App\Criticalmass\UploadFaker\UploadFakerInterface;
use App\Criticalmass\Visibility\ContentPlace;
use App\Entity\Ride;
use App\Entity\Track;
use App\Entity\TrackImportCandidate;
use App\Event\Track\TrackUploadedEvent;
use App\Repository\TrackImportCandidateRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use League\Flysystem\FilesystemOperator;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Vich\UploaderBundle\Handler\UploadHandlerInterface;

/**
 * Converts a confirmed upload candidate into a Track. The candidate's stored file is
 * already a normalised GPX, so this mirrors the former Strava importer: inject the file
 * via UploadFaker, persist, then dispatch TrackUploadedEvent to run the full enrichment.
 *
 * Everything in the database happens in one transaction; the candidate's file is deleted
 * only after the commit.
 */
class FileTrackImporter implements FileTrackImporterInterface
{
    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly UploadFakerInterface $uploadFaker,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly FilesystemOperator $trackFilesystem,
        private readonly ExistingTrackFinder $existingTrackFinder,
        private readonly UploadHandlerInterface $uploadHandler,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function importCandidate(TrackImportCandidate $candidate): Track
    {
        $ride = $candidate->getRide();

        if ($ride === null) {
            throw new \RuntimeException('Cannot import a candidate that is not assigned to a ride.');
        }

        if (!ContentPlace::isOpen($ride)) {
            throw new \RuntimeException('The city of the ride takes no tracks.');
        }

        $storagePath = $candidate->getTrackFilename();

        if ($storagePath === null) {
            throw new \RuntimeException('The stored candidate file is missing.');
        }

        $track = new Track();

        /** @var EntityManagerInterface $manager */
        $manager = $this->registry->getManager();

        try {
            $manager->wrapInTransaction(function (EntityManagerInterface $manager) use ($candidate, $ride, $storagePath, $track): void {
                $this->import($manager, $candidate, $ride, $storagePath, $track);
            });
        } catch (\Throwable $exception) {
            // Der EntityManager ist jetzt geschlossen und kennt Objekte, die es in der
            // Datenbank nicht gibt. Ohne neuen scheiterte auch jeder weitere Import.
            $this->registry->resetManager();
            $this->removeStoredTrackFile($track);

            throw $exception instanceof TrackCandidateConsumedException ? $exception : TrackImportFailedException::from($exception);
        }

        $this->deleteCandidateFile($storagePath);

        return $track;
    }

    private function import(EntityManagerInterface $manager, TrackImportCandidate $candidate, Ride $ride, string $storagePath, Track $track): void
    {
        $user = $candidate->getUser();

        // Importe desselben Kontos laufen nacheinander. Das Konto kommt zuerst: Auch die
        // Teilnahme sperrt es, und der neue Track verweist darauf — in anderer Reihenfolge
        // blockierten sich zwei Importe gegenseitig.
        $manager->lock($user, LockMode::PESSIMISTIC_WRITE);

        // Doppelklick oder zweiter Tab: Die wartende Anfrage findet die Zeile nicht mehr vor.
        if (!$this->candidateRepository()->lockCandidate($candidate)) {
            throw new TrackCandidateConsumedException('The candidate has already been consumed.');
        }

        // Die Schätzung der Tour ist ein Mittel über alle Tracks. Ein gleichzeitiger Import
        // eines anderen Kontos sähe diesen Track noch nicht und schriebe ein falsches Mittel.
        // Vor dem INSERT des Tracks, damit niemand die Sperre erst nachträglich verschärft.
        $manager->lock($ride, LockMode::PESSIMISTIC_WRITE);

        if (!$this->trackFilesystem->fileExists($storagePath)) {
            throw new \RuntimeException('The stored candidate file is missing.');
        }

        $replacedStravaTracks = $this->existingTrackFinder->find($user, $ride)->stravaTracks;

        $track
            ->setUser($user)
            ->setRide($ride)
            ->setSource($this->resolveSource($candidate));

        $tmpFilename = $this->uploadFaker->fakeUpload($track, 'trackFile', $this->trackFilesystem->read($storagePath), 'upload.gpx');

        try {
            $manager->persist($track);
            $manager->flush();
        } finally {
            $this->uploadFaker->discard($tmpFilename);
        }

        $this->eventDispatcher->dispatch(new TrackUploadedEvent($track), TrackUploadedEvent::NAME);

        $manager->remove($candidate);
        $manager->flush();

        // Dieselbe Fahrt aus der eigenen Datei ersetzt den über die Strava-API importierten
        // Track. Der alte wird nur ausgeblendet, nie gelöscht. Als letzter Schritt, weil
        // das Ausblenden auch sein Kartenbild vormerkt, und das rollt nicht mit zurück.
        foreach ($replacedStravaTracks as $stravaTrack) {
            $stravaTrack->setEnabled(false);
            $manager->flush();

            $this->eventDispatcher->dispatch(new TrackHiddenEvent($stravaTrack), TrackHiddenEvent::NAME);
        }
    }

    /**
     * Vich legt die Datei schon beim persist() ab; nach dem Zurückrollen gehört sie zu nichts.
     * Reißt die Verbindung beim COMMIT ab, kann der Track trotzdem gespeichert sein. Deshalb
     * fällt die Datei nur, wenn sicher keine Zeile auf sie zeigt.
     */
    private function removeStoredTrackFile(Track $track): void
    {
        $filename = $track->getTrackFilename();

        if (null === $filename) {
            return;
        }

        try {
            if ([] === $this->registry->getRepository(Track::class)->findBy(['trackFilename' => $filename], null, 1)) {
                $this->uploadHandler->remove($track, 'trackFile');
            }
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not clean up the track file of a failed import', ['filename' => $filename, 'exception' => $exception::class]);
        }
    }

    /**
     * Der Track ist hier schon gespeichert, ein Fehler darf den Import nicht mehr scheitern
     * lassen. Bleibt die Datei liegen, räumt PurgeTrackImportCandidatesCommand sie weg.
     */
    private function deleteCandidateFile(string $storagePath): void
    {
        try {
            if (!$this->candidateRepository()->isTrackFileReferenced($storagePath)) {
                $this->trackFilesystem->delete($storagePath);
            }
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not delete the file of an imported track candidate', ['filename' => $storagePath, 'exception' => $exception::class]);
        }
    }

    private function candidateRepository(): TrackImportCandidateRepository
    {
        /** @var TrackImportCandidateRepository $repository */
        $repository = $this->registry->getRepository(TrackImportCandidate::class);

        return $repository;
    }

    private function resolveSource(TrackImportCandidate $candidate): string
    {
        return 'fit' === TrackFileFormat::detect((string) $candidate->getOriginalName()) ? Track::TRACK_SOURCE_FIT : Track::TRACK_SOURCE_GPX;
    }
}
