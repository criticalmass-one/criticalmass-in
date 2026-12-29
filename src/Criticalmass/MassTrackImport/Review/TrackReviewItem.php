<?php declare(strict_types=1);

namespace App\Criticalmass\MassTrackImport\Review;

use App\Entity\Ride;
use App\Entity\TrackImportCandidate;

final readonly class TrackReviewItem
{
    /**
     * @param list<TrackSuggestion> $suggestions beste zuerst
     * @param list<Ride>            $rideChoices Touren im Zeitfenster der Datei, Vorschläge zuerst
     * @param array{0: float, 1: float}|null $meetingPoint
     */
    public function __construct(
        public TrackImportCandidate $candidate,
        public array $suggestions,
        public array $rideChoices,
        public ?array $meetingPoint,
        public bool $replacesStrava,
    ) {
    }

    public function isMatched(): bool
    {
        return null !== $this->candidate->getRide();
    }

    /**
     * Die Tour, die das Formular vorauswählt.
     */
    public function preselectedRide(): ?Ride
    {
        return $this->candidate->getRide() ?? ($this->suggestions[0] ?? null)?->ride;
    }

    public function suggestionFor(?Ride $ride): ?TrackSuggestion
    {
        foreach ($this->suggestions as $suggestion) {
            if (null !== $ride && $suggestion->ride->getId() === $ride->getId()) {
                return $suggestion;
            }
        }

        return null;
    }
}
