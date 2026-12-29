<?php declare(strict_types=1);

namespace App\Controller\Ride;

use App\Controller\AbstractController;
use App\Criticalmass\RideProfile\RideProfileBuilder;
use App\Entity\Ride;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

class RideProfileController extends AbstractController
{
    private const int MAX_AGE = 3600;

    /**
     * Höhen- und Tempoprofil sowie Critical-Maps-Gruppe einer Tour, nachgeladen
     * von der Tourseite, damit die Seite selbst nicht auf GPX und Critical Maps wartet.
     */
    #[Route('/{citySlug}/{rideIdentifier}/profil', name: 'caldera_criticalmass_ride_profile', methods: ['GET'], priority: 70)]
    public function profileAction(Ride $ride, RideProfileBuilder $builder): JsonResponse
    {
        if (!$ride->isEnabled()) {
            throw $this->createNotFoundException();
        }

        $response = new JsonResponse($builder->build($ride));
        $response->setPublic();
        $response->setMaxAge(self::MAX_AGE);

        return $response;
    }
}
