<?php declare(strict_types=1);

namespace App\Criticalmass\Statistic\RideEstimateCalculator;

use App\Entity\Ride;
use App\Entity\RideEstimate;

class RideEstimateCalculator extends AbstractRideEstimateCalculator
{
    public function calculate(): RideEstimateCalculatorInterface
    {
        $this->calculateDistance();
        $this->calculateDuration();
        $this->calculateParticipants();

        return $this;
    }

    protected function calculateDistance(): RideEstimateCalculator
    {
        $distance = 0.0;
        $distanceCounter = 0;

        foreach ($this->countedEstimates(static fn (RideEstimate $estimate): ?float => self::plausible($estimate->getEstimatedDistance(), Ride::MAX_ESTIMATED_DISTANCE)) as $estimate) {
            if ($estimate->getEstimatedDistance()) {
                $distance += $estimate->getEstimatedDistance();

                ++$distanceCounter;
            }
        }

        if ($distanceCounter) {
            $distance /= $distanceCounter;
        }

        $this->ride->setEstimatedDistance($distance);

        return $this;
    }

    protected function calculateDuration(): RideEstimateCalculator
    {
        $duration = 0.0;
        $durationCounter = 0;

        foreach ($this->countedEstimates(static fn (RideEstimate $estimate): ?float => self::plausible($estimate->getEstimatedDuration(), Ride::MAX_ESTIMATED_DURATION)) as $estimate) {
            if ($estimate->getEstimatedDuration()) {
                $duration += $estimate->getEstimatedDuration();

                ++$durationCounter;
            }
        }

        if ($durationCounter) {
            $duration /= $durationCounter;
        }

        $this->ride->setEstimatedDuration($duration);

        return $this;
    }

    protected function calculateParticipants(): RideEstimateCalculator
    {
        $participants = 0;
        $weightSum = 0.0;

        foreach ($this->countedEstimates(static fn (RideEstimate $estimate): ?int => $estimate->getEstimatedParticipants()) as $estimate) {
            if ($estimate->getEstimatedParticipants()) {
                $participants += $estimate->getEstimatedParticipants() * $estimate->getWeight();
                $weightSum += $estimate->getWeight();
            }
        }

        if ($weightSum > 0) {
            $participants = (int)ceil($participants / $weightSum);
        }

        $this->ride->setEstimatedParticipants($participants);

        return $this;
    }

    /**
     * Die Schaetzungen mit einem Wert, je Konto nur die juengste: Mehrere Tracks oder
     * aeltere Mehrfachabgaben eines Kontos zaehlen im Mittelwert einmal. Schaetzungen
     * ohne Konto zaehlen einzeln.
     *
     * @param callable(RideEstimate): (float|int|null) $value
     *
     * @return list<RideEstimate>
     */
    private function countedEstimates(callable $value): array
    {
        $counted = [];

        /** @var RideEstimate $estimate */
        foreach ($this->estimates as $estimate) {
            if (!$value($estimate)) {
                continue;
            }

            $key = $estimate->getUser() ? 'user-' . spl_object_id($estimate->getUser()) : 'estimate-' . spl_object_id($estimate);

            if (!isset($counted[$key]) || self::age($estimate) >= self::age($counted[$key])) {
                $counted[$key] = $estimate;
            }
        }

        return array_values($counted);
    }

    /** @return array{?\DateTimeInterface, int} */
    private static function age(RideEstimate $estimate): array
    {
        return [$estimate->getCreatedAt(), $estimate->getId() ?? \PHP_INT_MAX];
    }

    private static function plausible(?float $value, float $maximum): ?float
    {
        return null !== $value && $value > 0.0 && $value <= $maximum ? $value : null;
    }
}
