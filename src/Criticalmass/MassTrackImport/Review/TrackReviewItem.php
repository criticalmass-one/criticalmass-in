<?php declare(strict_types=1);

namespace App\Criticalmass\MassTrackImport\Review;

use App\Criticalmass\Visibility\ContentPlace;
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

    /**
     * Die beim Hochladen erkannte Tour, solange ihre Stadt offen ist.
     */
    public static function matchedRide(TrackImportCandidate $candidate): ?Ride
    {
        $ride = $candidate->getRide();

        return null !== $ride && ContentPlace::isOpen($ride) ? $ride : null;
    }

    public function isMatched(): bool
    {
        return null !== self::matchedRide($this->candidate);
    }

    /**
     * Die Tour, die das Formular vorauswählt.
     */
    public function preselectedRide(): ?Ride
    {
        return self::matchedRide($this->candidate) ?? ($this->suggestions[0] ?? null)?->ride;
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
