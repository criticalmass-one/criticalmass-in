<?php declare(strict_types=1);

namespace App\Criticalmass\MassTrackImport\Matching;

/**
 * Ein Punkt eines hochgeladenen Tracks: Lage und Zeit als Unix-Zeitstempel (UTC).
 */
final readonly class TrackPoint
{
    public function __construct(
        public float $latitude,
        public float $longitude,
        public int $timestamp,
    ) {
    }
}
