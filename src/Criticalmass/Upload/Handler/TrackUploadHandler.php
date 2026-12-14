<?php declare(strict_types=1);

namespace App\Criticalmass\Upload\Handler;

use App\Criticalmass\MassTrackImport\ExistingTracks\ExistingTrackFinder;
use App\Criticalmass\MassTrackImport\FileTrackImporter\FileTrackImporterInterface;
use App\Criticalmass\MassTrackImport\Matching\MatchResult;
use App\Criticalmass\MassTrackImport\Matching\RideMatch;
use App\Criticalmass\MassTrackImport\Matching\TrackRideMatcher;
use App\Criticalmass\MassTrackImport\UploadedTrackCandidate\UploadedTrackCandidateFactory;
use App\Criticalmass\Upload\UploadResult;
use App\Entity\TrackImportCandidate;
use App\Entity\User;
use Doctrine\Persistence\ManagerRegistry;
use League\Flysystem\FilesystemOperator;
use Psr\Log\LoggerInterface;

/**
 * Takes a single uploaded GPX/FIT/TCX file: parse it, ask TrackRideMatcher which ride it
 * belongs to, then publish it on that ride right away, park it for review, or drop it.
 *
 * Files without any ride nearby (or of another sport) are not stored at all: a full
 * export of someone's activities would otherwise bury the review page in commutes.
 */
class TrackUploadHandler
{
    private const CANDIDATE_DIRECTORY = 'candidates';

    public function __construct(
        private readonly UploadedTrackCandidateFactory $candidateFactory,
        private readonly TrackRideMatcher $matcher,
        private readonly FilesystemOperator $trackFilesystem,
        private readonly ManagerRegistry $registry,
        private readonly ExistingTrackFinder $existingTrackFinder,
        private readonly FileTrackImporterInterface $fileTrackImporter,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @throws \RuntimeException if the file cannot be parsed into a usable track
     */
    public function handle(string $filePath, string $originalName, User $user): UploadResult
    {
        $parsed = $this->candidateFactory->createFromUpload($filePath, $originalName, $user);
        $candidate = $parsed->getCandidate();
        $fileHash = (string) $candidate->getFileHash();

        if ($this->candidateAlreadyExists($user, $fileHash)) {
            return new UploadResult(UploadResult::KIND_TRACK, UploadResult::STATUS_DUPLICATE, 'Diese Datei hast du bereits hochgeladen.');
        }

        $result = $this->matcher->match($parsed->getPoints(), $candidate->getName(), $parsed->getSport());

        if (MatchResult::NOT_CYCLING === $result->status) {
            return new UploadResult(UploadResult::KIND_TRACK, UploadResult::STATUS_SKIPPED, sprintf('Keine Radfahrt (%s).', $parsed->getSport()));
        }

        if (MatchResult::NO_RIDE_NEARBY === $result->status) {
            return new UploadResult(UploadResult::KIND_TRACK, UploadResult::STATUS_SKIPPED, 'Keine Tour in der Nähe.');
        }

        $best = $result->best();
        $replacesStrava = false;

        if ($result->isMatched() && null !== $best) {
            $existing = $this->existingTrackFinder->find($user, $best->ride);

            if ($existing->hasOwnFile()) {
                return new UploadResult(UploadResult::KIND_TRACK, UploadResult::STATUS_DUPLICATE, sprintf('Zu „%s“ hast du schon einen Track.', $best->ride->getTitle()));
            }

            $replacesStrava = $existing->hasStravaTrack();
        }

        $storagePath = sprintf('%s/%s.gpx', self::CANDIDATE_DIRECTORY, $fileHash);
        $this->trackFilesystem->write($storagePath, $parsed->getGpxXml());
        $candidate->setTrackFilename($storagePath);

        $candidate->setRide($result->isMatched() ? $best?->ride : null);
        $candidate->setMatchInfo(array_map(static fn (RideMatch $match): array => [
            'ride' => (int) $match->ride->getId(),
            'score' => round($match->score, 2),
            'distance' => null !== $match->meetingPointDistance ? (int) round($match->meetingPointDistance) : null,
            'timestamp' => $match->meetingPointTimestamp,
            'kilometers' => $match->kilometersAfterMeetingPoint,
            'minutes' => $match->minutesAfterMeetingPoint,
            'shared' => $match->sharedRouteKilometers,
            'cityCenter' => $match->cityCenterFallback,
        ], $result->matches));

        $manager = $this->registry->getManager();
        $manager->persist($candidate);
        $manager->flush();

        // Eindeutig erkannt: Der Track geht sofort an die Tour, ohne Umweg über die Prüfung.
        if ($result->isMatched() && null !== $best) {
            try {
                $this->fileTrackImporter->importCandidate($candidate);
            } catch (\RuntimeException $exception) {
                // Der Kandidat bleibt mit seiner Tour liegen und lässt sich von Hand übernehmen.
                $this->logger->error('Track upload: immediate import failed', ['candidate' => $candidate->getId(), 'exception' => $exception]);

                return new UploadResult(UploadResult::KIND_TRACK, UploadResult::STATUS_PARKED, sprintf('Zur Prüfung, vermutlich „%s“.', $best->ride->getTitle()));
            }

            return new UploadResult(
                UploadResult::KIND_TRACK,
                UploadResult::STATUS_PUBLISHED,
                $replacesStrava ? 'Ersetzt deinen Strava-Track.' : '',
                $best->ride,
            );
        }

        return new UploadResult(UploadResult::KIND_TRACK, UploadResult::STATUS_PARKED, null !== $best
            ? sprintf('Zur Prüfung, vermutlich „%s“.', $best->ride->getTitle())
            : 'Zur Prüfung, keine Tour eindeutig.');
    }

    private function candidateAlreadyExists(User $user, string $fileHash): bool
    {
        return null !== $this->registry->getRepository(TrackImportCandidate::class)->findOneBy([
            'user' => $user,
            'fileHash' => $fileHash,
        ]);
    }
}
