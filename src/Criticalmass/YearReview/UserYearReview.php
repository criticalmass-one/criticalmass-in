<?php declare(strict_types=1);

namespace App\Criticalmass\YearReview;

use App\Entity\Ride;

/**
 * Persönlicher Jahresrückblick eines Nutzers.
 */
final readonly class UserYearReview
{
    /**
     * @param list<Ride>          $rides         Touren mit Zusage, eigenem Track oder Foto, chronologisch
     * @param array<int, int>     $ridesPerMonth Monat 1–12 → Anzahl Touren
     * @param array<string, int>  $cities        Stadt → Anzahl Touren, absteigend
     * @param list<int>           $years         alle Jahre des Nutzers, aufsteigend
     */
    public function __construct(
        public int $year,
        public array $rides,
        public int $confirmedParticipations,
        public array $ridesPerMonth,
        public array $cities,
        public int $trackCount,
        public float $trackKilometers,
        public float $trackHours,
        public int $photoCount,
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

    public function longestMonthStreak(): int
    {
        $longest = 0;
        $current = 0;

        foreach ($this->ridesPerMonth as $count) {
            $current = $count > 0 ? $current + 1 : 0;
            $longest = max($longest, $current);
        }

        return $longest;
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
