<?php declare(strict_types=1);

namespace App\Controller\Profile;

use App\Controller\AbstractController;
use App\Criticalmass\UserHeatmap\UserHeatmapProvider;
use App\Entity\User;
use App\Form\Type\UserHeatmapFilterType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Alle eigenen Tracks auf einer Karte — nur für den angemeldeten Nutzer selbst.
 *
 * Der Browser holt den Bestand einmal in einem Stück (höchstens ein paar hundert
 * Tracks) und filtert danach selbst.
 */
#[IsGranted('ROLE_USER')]
class HeatmapController extends AbstractController
{
    #[Route('/profile/heatmap', name: 'criticalmass_user_heatmap', methods: ['GET'], priority: 180)]
    public function showAction(#[CurrentUser] User $user, UserHeatmapProvider $provider, FormFactoryInterface $formFactory): Response
    {
        $response = $this->render('Profile/Heatmap/show.html.twig', [
            'form' => $formFactory->createNamed('', UserHeatmapFilterType::class, null, $provider->filterChoices($user)),
        ]);
        $response->setPrivate();
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }

    #[Route('/profile/heatmap/tracks', name: 'criticalmass_user_heatmap_tracks', methods: ['GET'], priority: 180)]
    public function tracksAction(#[CurrentUser] User $user, UserHeatmapProvider $provider): JsonResponse
    {
        $response = new JsonResponse(['tracks' => $provider->tracks($user)]);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
