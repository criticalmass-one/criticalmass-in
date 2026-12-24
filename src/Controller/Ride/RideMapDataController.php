<?php declare(strict_types=1);

namespace App\Controller\Ride;

use App\Controller\AbstractController;
use App\Entity\Ride;
use App\Repository\PhotoRepository;
use App\Repository\TrackRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Tracks und Fotopositionen fuer die Karte der Tourseite. Bewusst ausserhalb von
 * /api, wo Tracks und Fotos ein API-Token verlangen, und nur mit dem, was die
 * Karte zeichnet: keine IDs, Zeiten oder Konten.
 */
class RideMapDataController extends AbstractController
{
    #[Route('/{citySlug}/{rideIdentifier}/mapdata', name: 'caldera_criticalmass_ride_map_data', methods: ['GET'], priority: 70)]
    public function mapDataAction(Ride $ride, TrackRepository $trackRepository, PhotoRepository $photoRepository): JsonResponse
    {
        $response = new JsonResponse([
            'tracks' => $trackRepository->findMapLinesByRide($ride),
            // Wie /api/…/listPhotos: Touren mit eingeschraenktem Fotozugriff geben keine Positionen heraus.
            'photos' => $ride->getRestrictedPhotoAccess() ? [] : $photoRepository->findMapPositionsByRide($ride),
        ]);
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
