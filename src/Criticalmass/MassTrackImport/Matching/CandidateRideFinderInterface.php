<?php declare(strict_types=1);

namespace App\Criticalmass\MassTrackImport\Matching;

use App\Entity\Ride;

interface CandidateRideFinderInterface
{
    /**
     * Aktive Touren, die zwischen den beiden Zeitpunkten beginnen.
     *
     * @return list<Ride>
     */
    public function findStartingBetween(\DateTimeInterface $from, \DateTimeInterface $until): array;
}
