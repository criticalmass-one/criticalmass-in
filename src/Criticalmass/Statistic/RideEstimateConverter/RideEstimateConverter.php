<?php declare(strict_types=1);

namespace App\Criticalmass\Statistic\RideEstimateConverter;

use App\Entity\Ride;
use App\Entity\RideEstimate;
use App\Entity\Track;
use Doctrine\Persistence\ManagerRegistry;

class RideEstimateConverter implements RideEstimateConverterInterface
{
    /** @var ManagerRegistry $registry */
    protected $registry;

    public function __construct(ManagerRegistry $registry)
    {
        $this->registry = $registry;
    }

    public function addEstimateFromTrack(Track $track, bool $flush = true): RideEstimateConverterInterface
    {
        if ($track->getRideEstimate()) {
            $re = $track->getRideEstimate();
        } elseif ($track->getEnabled() && !$track->getDeleted()) {
            // Nur sichtbare Tracks gehen in die Zahlen der Tour ein.
            $re = new RideEstimate();
            $re
                ->setRide($track->getRide())
                ->setUser($track->getUser())
                ->setTrack($track)
                ->setEstimatedDistance($this->within($track->getDistance(), Ride::MAX_ESTIMATED_DISTANCE))
                ->setEstimatedDuration($this->within($this->calculateDurationInHours($track), Ride::MAX_ESTIMATED_DURATION));

            $track->setRideEstimate($re);

            $this->registry->getManager()->persist($re);

            if ($flush) {
                $this->registry->getManager()->flush();
            }
        }

        return $this;
    }

    protected function calculateDurationInSeconds(Track $track): int
    {
        if ($track->getStartDateTime() && $track->getEndDateTime()) {
            return $track->getEndDateTime()->getTimestamp() - $track->getStartDate()->getTimestamp();
        }

        return 0;
    }

    protected function calculateDurationInHours(Track $track): float
    {
        if ($durationInSeconds = $this->calculateDurationInSeconds($track)) {
            return $durationInSeconds / 3600.0;
        }

        return 0;
    }

    /** Zeiten und Strecke stammen aus der Datei; Werte ausserhalb des Rahmens zaehlen als unbekannt. */
    private function within(?float $value, float $maximum): ?float
    {
        return null !== $value && $value >= 0.0 && $value <= $maximum ? $value : null;
    }
}
