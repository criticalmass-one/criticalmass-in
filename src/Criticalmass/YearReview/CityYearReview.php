<?php declare(strict_types=1);

namespace App\Criticalmass\YearReview;

use App\Entity\City;
use App\Entity\Photo;
use App\Entity\Ride;

/**
 * Kennzahlen einer Stadt für ein Kalenderjahr (Ortszeit der Stadt).
 */
final readonly class CityYearReview
{
    /**
     * @param list<Ride>  $rides           gefahrene (aktive) Touren, chronologisch
     * @param array<int, int> $ridesPerMonth Monat 1–12 → Anzahl Touren
     * @param list<Photo> $samplePhotos    höchstens sechs, je Tour eines
     * @param list<int>   $years           alle Jahre der Stadt mit Touren, aufsteigend
     */
    public function __construct(
        public City $city,
        public int $year,
        public array $rides,
        public int $cancelledRides,
        public array $ridesPerMonth,
        public int $longestMonthStreak,
        public int $criticalMapsRides,
        public int $criticalMapsDevices,
        public ?RideHighlight $mostDevices,
        public float $groupRouteKilometers,
        public ?RideHighlight $longestGroupRoute,
        public ?RideHighlight $mostEstimatedParticipants,
        public ?RideHighlight $warmest,
        public ?RideHighlight $coldest,
        public ?RideHighlight $wettest,
        public int $photoCount,
        public array $samplePhotos,
        public int $trackCount,
        public array $years,
    ) {
    }

    public function rideCount(): int
    {
        return count($this->rides);
    }

    public function monthsWithRides(): int
    {
        return count(array_filter($this->ridesPerMonth));
    }

    public function previousYear(): ?int
    {
        $earlier = array_filter($this->years, fn (int $year): bool => $year < $this->year);

        return $earlier ? max($earlier) : null;
    }

    public function nextYear(): ?int
    {
        $later = array_filter($this->years, fn (int $year): bool => $year > $this->year);

        return $later ? min($later) : null;
    }
}
