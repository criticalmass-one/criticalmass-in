<?php declare(strict_types=1);

namespace App\Criticalmass\MassTrackImport\Review;

use App\Entity\Ride;

/**
 * Eine vorgeschlagene Tour mit dem, was der Zuordner dazu gemessen hat.
 */
final readonly class TrackSuggestion
{
    public function __construct(
        public Ride $ride,
        public float $score,
        public ?int $meetingPointDistance,
        public ?\DateTimeImmutable $meetingPointTime,
        public float $kilometersAfter,
        public float $sharedKilometers,
        public bool $cityCenter,
    ) {
    }
}
