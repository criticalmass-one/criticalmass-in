<?php declare(strict_types=1);

namespace App\Criticalmass\Image\PhotoPlacement;

use App\Entity\City;
use App\Entity\Photo;
use App\Entity\Ride;
use App\Repository\RideRouteRepository;
use App\Repository\TrackRepository;

/**
 * Woran man sich beim Verorten von Fotos auf der Karte orientiert: die Linien
 * der Tour und ein Ausgangspunkt fuer Fotos, die noch keine Position haben.
 *
 * Gezeigt wird nur, was die Tourseite ohnehin jedem zeigt — die sichtbaren
 * Tracks (wie /{stadt}/{tour}/mapdata) und der Routenverlauf einer nicht
 * abgesagten Tour. Nie 0/0 als Ausgangspunkt.
 */
final readonly class PlacementMap
{
    public function __construct(
        private TrackRepository $trackRepository,
        private RideRouteRepository $rideRouteRepository,
    ) {
    }

    /**
     * @return array{lines: list<array{polyline: string, color: string}>, route: ?string, center: ?array{latitude: float, longitude: float, zoom: int}}
     */
    public function forPhoto(Photo $photo): array
    {
        return $this->build($photo->getRide(), $photo->getCity());
    }

    /**
     * @return array{lines: list<array{polyline: string, color: string}>, route: ?string, center: ?array{latitude: float, longitude: float, zoom: int}}
     */
    public function forRide(Ride $ride): array
    {
        return $this->build($ride, $ride->getCity());
    }

    /**
     * @return array{lines: list<array{polyline: string, color: string}>, route: ?string, center: ?array{latitude: float, longitude: float, zoom: int}}
     */
    private function build(?Ride $ride, ?City $city): array
    {
        $lines = [];
        $route = null;
        $center = null;

        if (null !== $ride) {
            $lines = $this->trackRepository->findMapLinesByRide($ride);
            $route = $ride->isEnabled() ? $this->rideRouteRepository->findActiveForRide($ride)?->getPolyline() : null;
            $center = self::point($ride->getLatitude(), $ride->getLongitude(), 14);
            $city ??= $ride->getCity();
        }

        $center ??= self::point($city?->getLatitude(), $city?->getLongitude(), 12);

        return ['lines' => $lines, 'route' => '' === $route ? null : $route, 'center' => $center];
    }

    /**
     * @return array{latitude: float, longitude: float, zoom: int}|null
     */
    private static function point(?float $latitude, ?float $longitude, int $zoom): ?array
    {
        if (null === $latitude || null === $longitude || 0.0 === $latitude || 0.0 === $longitude) {
            return null;
        }

        return ['latitude' => $latitude, 'longitude' => $longitude, 'zoom' => $zoom];
    }
}
