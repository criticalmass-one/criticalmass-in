<?php declare(strict_types=1);

namespace App\Criticalmass\Upload\Handler;

use App\Criticalmass\MassTrackImport\ExistingTracks\ExistingTrackFinder;
use App\Criticalmass\MassTrackImport\Matching\MatchResult;
use App\Criticalmass\MassTrackImport\Matching\RideMatch;
use App\Criticalmass\MassTrackImport\Matching\TrackRideMatcher;
use App\Criticalmass\MassTrackImport\UploadedTrackCandidate\UploadedTrackCandidateFactory;
use App\Criticalmass\Upload\UploadCandidateStore;
use App\Criticalmass\Upload\UploadResult;
use App\Entity\TrackImportCandidate;
use App\Entity\User;
use Doctrine\Persistence\ManagerRegistry;
use League\Flysystem\FilesystemOperator;

/**
 * Stages a single uploaded GPX/FIT file: parse it, ask TrackRideMatcher which ride it
 * belongs to, then store it as a matched candidate, park it for review, or drop it.
 *
 * The stored file carries the account in its path (candidates/<user>/<hash>.gpx): two
 * accounts may upload the same file, and either may discard its own copy.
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
        private readonly UploadCandidateStore $candidateStore,
        private readonly ExistingTrackFinder $existingTrackFinder,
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

        $storagePath = sprintf('%s/%d/%s.gpx', self::CANDIDATE_DIRECTORY, $user->getId(), $fileHash);
        $gpxXml = $parsed->getGpxXml();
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

        $this->candidateStore->store(
            $this->trackFilesystem,
            $storagePath,
            $gpxXml,
            $candidate,
            fn (): bool => null !== $this->registry->getRepository(TrackImportCandidate::class)->findOneBy(['trackFilename' => $storagePath]),
        );

        if ($result->isMatched() && null !== $best) {
            return new UploadResult(UploadResult::KIND_TRACK, UploadResult::STATUS_MATCHED, sprintf(
                $replacesStrava ? 'Der Tour „%s“ zugeordnet, ersetzt deinen Strava-Track.' : 'Der Tour „%s“ zugeordnet.',
                $best->ride->getTitle(),
            ), strlen($gpxXml));
        }

        return new UploadResult(UploadResult::KIND_TRACK, UploadResult::STATUS_PARKED, null !== $best
            ? sprintf('Zur Prüfung, vermutlich „%s“.', $best->ride->getTitle())
            : 'Zur Prüfung, keine Tour eindeutig.', strlen($gpxXml));
    }

    private function candidateAlreadyExists(User $user, string $fileHash): bool
    {
        return null !== $this->registry->getRepository(TrackImportCandidate::class)->findOneBy([
            'user' => $user,
            'fileHash' => $fileHash,
        ]);
    }
}
