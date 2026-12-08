<?php declare(strict_types=1);

namespace App\Criticalmass\MassTrackImport\ExistingTracks;

use App\Entity\Ride;
use App\Entity\Track;
use App\Entity\User;
use App\Repository\TrackRepository;

class ExistingTrackFinder
{
    public function __construct(
        private readonly TrackRepository $trackRepository,
    ) {
    }

    public function find(User $user, Ride $ride): ExistingTracks
    {
        $ownFiles = [];
        $stravaTracks = [];

        foreach ($this->trackRepository->findVisibleByUserAndRide($user, $ride) as $track) {
            // 65 alte Tracks tragen 0 als Strava-ID und stammen trotzdem aus Dateien.
            if ((int) $track->getStravaActivityId() > 0) {
                $stravaTracks[] = $track;
            } else {
                $ownFiles[] = $track;
            }
        }

        return new ExistingTracks($ownFiles, $stravaTracks);
    }
}
