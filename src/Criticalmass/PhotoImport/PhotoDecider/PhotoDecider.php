<?php declare(strict_types=1);

namespace App\Criticalmass\PhotoImport\PhotoDecider;

use App\Criticalmass\Geo\Coord\Coord;
use App\Criticalmass\Geo\GeoUtil\GeoUtil;
use App\Entity\PhotoImportCandidate;
use App\Entity\Ride;
use App\Entity\User;
use App\Repository\ParticipationRepository;
use App\Repository\RideRepository;
use App\Repository\TrackRepository;

/**
 * Decides which ride a gallery of photos belongs to.
 *
 * Photos are grouped into a gallery by their capture date, and that date is the
 * primary signal: a gallery can only match a ride that took place the same day.
 *
 * Two levels of certainty:
 *
 * - decideConfidently(): something ties the uploader to one ride of that day — the
 *   geotagged photos were taken close to its meeting point, or (without usable GPS)
 *   the user has a track on exactly one ride, or announced participation in exactly
 *   one. Such a gallery is published without asking.
 * - decideForGallery(): additionally suggests the nearest ride within a wide radius,
 *   or the only ride of the day. A suggestion is merely preselected for the user.
 */
class PhotoDecider implements PhotoDeciderInterface
{
    /** Vorschlag: nächste Tour im weiten Umkreis. */
    private const MATCH_RADIUS_KM = 50.0;

    /** Ohne Rückfrage: Die Fotos entstanden im Umkreis einer üblichen Tourstrecke. */
    private const CONFIDENT_RADIUS_KM = 10.0;

    public function __construct(
        private readonly RideRepository $rideRepository,
        private readonly TrackRepository $trackRepository,
        private readonly ParticipationRepository $participationRepository,
    ) {
    }

    public function decideForGallery(?\DateTime $galleryDate, array $candidates): ?Ride
    {
        if ($galleryDate === null) {
            return null;
        }

        /** @var list<Ride> $rides */
        $rides = $this->rideRepository->findByDate($galleryDate);

        if (count($rides) === 0) {
            return null;
        }

        $confident = $this->confidentRide($rides, $candidates);

        if ($confident !== null) {
            return $confident;
        }

        $galleryCoord = $this->averageCoord($candidates);

        if ($galleryCoord === null) {
            // No GPS to disambiguate — only safe when the day had a single ride.
            return count($rides) === 1 ? $rides[0] : null;
        }

        return $this->nearestRideWithinRadius($rides, $galleryCoord, self::MATCH_RADIUS_KM);
    }

    public function decideConfidently(?\DateTime $galleryDate, array $candidates): ?Ride
    {
        if ($galleryDate === null) {
            return null;
        }

        /** @var list<Ride> $rides */
        $rides = $this->rideRepository->findByDate($galleryDate);

        return $this->confidentRide($rides, $candidates);
    }

    /**
     * @param list<Ride>                 $rides
     * @param list<PhotoImportCandidate> $candidates
     */
    private function confidentRide(array $rides, array $candidates): ?Ride
    {
        if ($rides === []) {
            return null;
        }

        $galleryCoord = $this->averageCoord($candidates);

        if ($galleryCoord !== null) {
            $nearby = $this->nearestRideWithinRadius($rides, $galleryCoord, self::CONFIDENT_RADIUS_KM);

            if ($nearby !== null) {
                return $nearby;
            }

            // Die Fotos entstanden weitab jeder Tour dieses Tages — dann sagt auch ein
            // Track oder eine Zusage nichts über diese Bilder.
            if ($this->nearestRideWithinRadius($rides, $galleryCoord, self::MATCH_RADIUS_KM) === null) {
                return null;
            }
        }

        $user = $candidates === [] ? null : $candidates[0]->getUser();

        if (!$user instanceof User) {
            return null;
        }

        $ridesWithTrack = $this->trackRepository->findRidesWithVisibleTrack($user, $rides);

        if (count($ridesWithTrack) === 1) {
            return $ridesWithTrack[0];
        }

        if (count($ridesWithTrack) > 1) {
            return null;
        }

        $attendedRides = $this->participationRepository->findRidesAttendedBy($user, $rides);

        return count($attendedRides) === 1 ? $attendedRides[0] : null;
    }

    /**
     * @param list<PhotoImportCandidate> $candidates
     */
    private function averageCoord(array $candidates): ?Coord
    {
        $latitudes = [];
        $longitudes = [];

        foreach ($candidates as $candidate) {
            $latitude = $candidate->getLatitude();
            $longitude = $candidate->getLongitude();

            if ($latitude !== null && $longitude !== null) {
                $latitudes[] = $latitude;
                $longitudes[] = $longitude;
            }
        }

        if ($latitudes === []) {
            return null;
        }

        return new Coord(
            array_sum($latitudes) / count($latitudes),
            array_sum($longitudes) / count($longitudes),
        );
    }

    /**
     * @param list<Ride> $rides
     */
    private function nearestRideWithinRadius(array $rides, Coord $galleryCoord, float $radius): ?Ride
    {
        $nearestRide = null;
        $nearestDistance = $radius;

        foreach ($rides as $ride) {
            $latitude = $ride->getLatitude();
            $longitude = $ride->getLongitude();

            if ($latitude === null || $longitude === null) {
                continue;
            }

            $distance = GeoUtil::calculateDistance(
                new Coord($latitude, $longitude),
                $galleryCoord,
            );

            if ($distance <= $nearestDistance) {
                $nearestDistance = $distance;
                $nearestRide = $ride;
            }
        }

        return $nearestRide;
    }
}
