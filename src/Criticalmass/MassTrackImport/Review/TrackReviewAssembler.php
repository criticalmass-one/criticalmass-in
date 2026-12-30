<?php declare(strict_types=1);

namespace App\Criticalmass\MassTrackImport\Review;

use App\Criticalmass\Visibility\ContentPlace;
use App\Criticalmass\MassTrackImport\ExistingTracks\ExistingTrackFinder;
use App\Criticalmass\MassTrackImport\Matching\CandidateRideFinderInterface;
use App\Criticalmass\MassTrackImport\Matching\TrackRideMatcher;
use App\Entity\Ride;
use App\Entity\TrackImportCandidate;
use App\Entity\User;
use App\Repository\TrackImportCandidateRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Baut die Track-Hälfte der Prüfseite: je hochgeladener Datei die Vorschläge samt
 * Begründung und die Touren, die zeitlich überhaupt infrage kommen.
 */
class TrackReviewAssembler
{
    /**
     * Zur Auswahl stehen Touren, die bis zu vier Stunden vor Beginn der Aufzeichnung losfuhren
     * (Dazustoßen unterwegs) oder bis 45 Minuten nach ihrem Ende (früh am Treffpunkt).
     */
    private const int EARLIEST_RIDE_BEFORE_START_SECONDS = 4 * 60 * 60;
    private const int LATEST_RIDE_AFTER_START_SECONDS = 45 * 60;

    /** Touren weiter weg von Anfang und Ende der Datei stehen nicht zur Wahl. */
    private const float CHOICE_RADIUS_METERS = 50_000.0;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CandidateRideFinderInterface $rideFinder,
        private readonly ExistingTrackFinder $existingTrackFinder,
    ) {
    }

    /**
     * @return list<TrackReviewItem> neueste Aufzeichnung zuerst
     */
    public function items(User $user): array
    {
        /** @var TrackImportCandidateRepository $repository */
        $repository = $this->entityManager->getRepository(TrackImportCandidate::class);

        $candidates = [
            ...$repository->findMatchedUploadCandidatesForUser($user),
            ...$repository->findParkedUploadCandidatesForUser($user),
        ];

        usort($candidates, static fn (TrackImportCandidate $a, TrackImportCandidate $b): int => $b->getStartDateTime() <=> $a->getStartDateTime());

        return array_map(fn (TrackImportCandidate $candidate): TrackReviewItem => $this->item($candidate, $user), $candidates);
    }

    /**
     * @param list<TrackReviewItem> $items
     *
     * @return array<string, list<TrackReviewItem>> je Monat (`Y-m`), Reihenfolge wie übergeben
     */
    public function byMonth(array $items): array
    {
        $groups = [];

        foreach ($items as $item) {
            $groups[$item->candidate->getStartDateTime()->format('Y-m')][] = $item;
        }

        return $groups;
    }

    public function item(TrackImportCandidate $candidate, User $user): TrackReviewItem
    {
        $suggestions = $this->suggestions($candidate);
        $choices = [];

        foreach ([$candidate->getRide(), ...array_map(static fn (TrackSuggestion $s): Ride => $s->ride, $suggestions), ...$this->ridesInWindow($candidate)] as $ride) {
            if (null !== $ride && null !== $ride->getId()) {
                $choices[$ride->getId()] ??= $ride;
            }
        }

        $shownRide = $candidate->getRide() ?? ($suggestions[0] ?? null)?->ride;

        return new TrackReviewItem(
            candidate: $candidate,
            suggestions: $suggestions,
            rideChoices: array_values($choices),
            meetingPoint: $this->meetingPoint($shownRide),
            replacesStrava: null !== $candidate->getRide() && $this->existingTrackFinder->find($user, $candidate->getRide())->hasStravaTrack(),
        );
    }

    /**
     * Darf die Datei dieser Tour zugeordnet werden? Nur Touren aus dem Zeitfenster.
     */
    public function isChoosable(TrackImportCandidate $candidate, Ride $ride): bool
    {
        foreach ($this->item($candidate, $candidate->getUser())->rideChoices as $choice) {
            if ($choice->getId() === $ride->getId()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<TrackSuggestion>
     */
    private function suggestions(TrackImportCandidate $candidate): array
    {
        $suggestions = [];

        foreach ($candidate->getMatchInfo() as $info) {
            $ride = $this->entityManager->find(Ride::class, $info['ride']);

            if (!$ride instanceof Ride || !$ride->isEnabled() || !ContentPlace::isOpen($ride)) {
                continue;
            }

            $suggestions[] = new TrackSuggestion(
                ride: $ride,
                score: (float) $info['score'],
                meetingPointDistance: $info['distance'],
                meetingPointTime: null !== $info['timestamp'] ? new \DateTimeImmutable('@' . $info['timestamp']) : null,
                kilometersAfter: (float) $info['kilometers'],
                sharedKilometers: (float) $info['shared'],
                cityCenter: (bool) $info['cityCenter'],
            );
        }

        return $suggestions;
    }

    /**
     * @return list<Ride>
     */
    private function ridesInWindow(TrackImportCandidate $candidate): array
    {
        $start = $candidate->getStartDateTime()->getTimestamp();
        $end = $start + max(0, (int) $candidate->getElapsedTime());

        // Laenger als einen Tag (geparkt, Fund G3): nur je einen Tag am Anfang und
        // am Ende absuchen. Die Spanne stammt ungeprueft aus der Datei; ueber Jahre
        // geladen, holte jeder Aufruf der Pruefseite Tausende Touren je Datei.
        if ($end - $start > TrackRideMatcher::MAX_TRACK_SPAN_SECONDS) {
            $windows = [
                [$start, $start + TrackRideMatcher::MAX_TRACK_SPAN_SECONDS],
                [$end - TrackRideMatcher::MAX_TRACK_SPAN_SECONDS, $end],
            ];
        } else {
            $windows = [[$start, $end]];
        }

        $rides = [];

        foreach ($windows as [$from, $until]) {
            foreach ($this->ridesStartingAround($from, $until) as $ride) {
                $rides[$ride->getId() ?? spl_object_id($ride)] = $ride;
            }
        }

        $rides = array_values($rides);

        $ends = [
            [$candidate->getStartLatitude(), $candidate->getStartLongitude()],
            [$candidate->getEndLatitude(), $candidate->getEndLongitude()],
        ];

        $rides = array_values(array_filter($rides, static function (Ride $ride) use ($ends): bool {
            $latitude = $ride->getLatitude() ?? $ride->getCity()?->getLatitude();
            $longitude = $ride->getLongitude() ?? $ride->getCity()?->getLongitude();

            if (null === $latitude || null === $longitude) {
                return false;
            }

            foreach ($ends as [$endLatitude, $endLongitude]) {
                if (TrackRideMatcher::meters($endLatitude, $endLongitude, (float) $latitude, (float) $longitude) <= self::CHOICE_RADIUS_METERS) {
                    return true;
                }
            }

            return false;
        }));

        usort($rides, static fn (Ride $a, Ride $b): int => $a->getDateTime() <=> $b->getDateTime());

        return $rides;
    }

    /**
     * @return list<Ride>
     */
    private function ridesStartingAround(int $from, int $until): array
    {
        $utc = new \DateTimeZone('UTC');

        return $this->rideFinder->findStartingBetween(
            (new \DateTimeImmutable('@' . ($from - self::EARLIEST_RIDE_BEFORE_START_SECONDS)))->setTimezone($utc),
            (new \DateTimeImmutable('@' . ($until + self::LATEST_RIDE_AFTER_START_SECONDS)))->setTimezone($utc),
        );
    }

    /**
     * @return array{0: float, 1: float}|null
     */
    private function meetingPoint(?Ride $ride): ?array
    {
        if (null === $ride || null === $ride->getLatitude() || null === $ride->getLongitude()) {
            return null;
        }

        return [(float) $ride->getLatitude(), (float) $ride->getLongitude()];
    }
}
