<?php declare(strict_types=1);

namespace App\Criticalmass\MassTrackImport\FileTrackImporter;

use App\Criticalmass\MassTrackImport\ExistingTracks\ExistingTrackFinder;
use App\Criticalmass\MassTrackImport\UploadedTrackCandidate\TrackFileFormat;
use App\Event\Track\TrackHiddenEvent;
use App\Criticalmass\UploadFaker\UploadFakerInterface;
use App\Entity\Track;
use App\Entity\TrackImportCandidate;
use App\Event\Track\TrackUploadedEvent;
use App\Repository\TrackImportCandidateRepository;
use Doctrine\Persistence\ManagerRegistry;
use League\Flysystem\FilesystemOperator;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Converts a confirmed upload candidate into a Track. The candidate's stored file is
 * already a normalised GPX, so this mirrors the former Strava importer: inject the file
 * via UploadFaker, persist, then dispatch TrackUploadedEvent to run the full enrichment.
 */
class FileTrackImporter implements FileTrackImporterInterface
{
    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly UploadFakerInterface $uploadFaker,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly FilesystemOperator $trackFilesystem,
        private readonly ExistingTrackFinder $existingTrackFinder,
    ) {
    }

    public function importCandidate(TrackImportCandidate $candidate): Track
    {
        $ride = $candidate->getRide();

        if ($ride === null) {
            throw new \RuntimeException('Cannot import a candidate that is not assigned to a ride.');
        }

        $storagePath = $candidate->getTrackFilename();

        if ($storagePath === null || !$this->trackFilesystem->fileExists($storagePath)) {
            throw new \RuntimeException('The stored candidate file is missing.');
        }

        $user = $candidate->getUser();
        $replacedStravaTracks = $this->existingTrackFinder->find($user, $ride)->stravaTracks;

        $track = new Track();
        $track
            ->setUser($user)
            ->setUsername($user->getUsername())
            ->setRide($ride)
            ->setSource($this->resolveSource($candidate));

        $tmpFilename = $this->uploadFaker->fakeUpload($track, 'trackFile', $this->trackFilesystem->read($storagePath), 'upload.gpx');

        $manager = $this->registry->getManager();

        try {
            $manager->persist($track);
            $manager->flush();
        } finally {
            $this->uploadFaker->discard($tmpFilename);
        }

        $this->eventDispatcher->dispatch(new TrackUploadedEvent($track), TrackUploadedEvent::NAME);

        // Dieselbe Fahrt aus der eigenen Datei ersetzt den über die Strava-API importierten
        // Track. Der alte wird nur ausgeblendet, nie gelöscht.
        foreach ($replacedStravaTracks as $stravaTrack) {
            $stravaTrack->setEnabled(false);
            $manager->flush();

            $this->eventDispatcher->dispatch(new TrackHiddenEvent($stravaTrack), TrackHiddenEvent::NAME);
        }

        /** @var TrackImportCandidateRepository $repository */
        $repository = $this->registry->getRepository(TrackImportCandidate::class);

        // The candidate has been consumed — drop it and its stored file.
        if (!$repository->isTrackFileShared($candidate)) {
            $this->trackFilesystem->delete($storagePath);
        }

        $manager->remove($candidate);
        $manager->flush();

        return $track;
    }

    private function resolveSource(TrackImportCandidate $candidate): string
    {
        return 'fit' === TrackFileFormat::detect((string) $candidate->getOriginalName()) ? Track::TRACK_SOURCE_FIT : Track::TRACK_SOURCE_GPX;
    }
}
