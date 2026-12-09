<?php declare(strict_types=1);

namespace App\Criticalmass\YearReview;

use App\Entity\Ride;

/**
 * Eine Tour, die in einer Kennzahl heraussticht, mit dem Wert dazu.
 */
final readonly class RideHighlight
{
    public function __construct(
        public Ride $ride,
        public float $value,
    ) {
    }
}
