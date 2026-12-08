<?php declare(strict_types=1);

namespace App\Criticalmass\MassTrackImport\Matching;

use App\Entity\Ride;

/**
 * Wie gut ein Track zu einer Tour passt, samt der Belege dafür.
 */
final readonly class RideMatch
{
    public function __construct(
        public Ride $ride,
        public float $score,
        /** Kleinster Abstand zum Treffpunkt im Startfenster in Metern, null ohne Punkt im Fenster. */
        public ?float $meetingPointDistance,
        /** Zeitpunkt dieses Abstands (Unix-Zeitstempel). */
        public ?int $meetingPointTimestamp,
        /** Index des Trackpunkts am Treffpunkt, Grundlage für das Kürzen der Anfahrt. */
        public ?int $meetingPointIndex,
        /** Gefahrene Kilometer und Minuten ab dem Treffpunkt. */
        public float $kilometersAfterMeetingPoint,
        public int $minutesAfterMeetingPoint,
        /** Der Treffpunkt ist nur die Stadtmitte, weil die Tour keinen hat. */
        public bool $cityCenterFallback,
        /** Kilometer, die der Track entlang der Strecken anderer Teilnehmer gefahren ist. */
        public float $sharedRouteKilometers,
        public bool $nameMatches,
    ) {
    }
}
