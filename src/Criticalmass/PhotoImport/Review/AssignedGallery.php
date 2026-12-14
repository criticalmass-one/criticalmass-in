<?php declare(strict_types=1);

namespace App\Criticalmass\PhotoImport\Review;

use App\Entity\Ride;

final readonly class AssignedGallery
{
    public function __construct(
        public Ride $ride,
        public int $photoCount,
    ) {
    }
}
