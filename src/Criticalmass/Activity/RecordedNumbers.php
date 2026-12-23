<?php declare(strict_types=1);

namespace App\Criticalmass\Activity;

/**
 * Kennzahlen, wie die Quelle sie nennt. Sie gehen den selbst gerechneten vor, damit eine
 * übernommene Aktivität dieselben Zahlen zeigt wie dort; null heißt: selbst rechnen.
 */
final readonly class RecordedNumbers
{
    public function __construct(
        /** Kilometer */
        public ?float $distance = null,
        public ?int $elapsedSeconds = null,
        public ?int $movingSeconds = null,
        /** Meter */
        public ?float $elevationGain = null,
        /** km/h */
        public ?float $averageSpeed = null,
        /** km/h */
        public ?float $maxSpeed = null,
    ) {
    }
}
