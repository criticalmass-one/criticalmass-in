<?php declare(strict_types=1);

namespace App\Controller\Profile;

use App\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Weg zur frischen Anmeldung fuer Formulare, die sie verlangen (Passkey anlegen
 * oder loeschen, API-Token beantragen, Facebook/Strava trennen, andere Geraete
 * abmelden). Wer nur ueber ein Remember-me-Cookie angemeldet ist, landet per GET
 * auf /login; die Firewall merkt sich diese Adresse und schickt ihn nach der
 * Anmeldung hierher und weiter zum Formular. Ein POST-Formular selbst wuerde kein
 * Sprungziel hinterlassen.
 *
 * Ziele sind feste Routen, keine freien Adressen (kein offener Redirect).
 */
#[IsGranted('IS_AUTHENTICATED_FULLY')]
class ReauthenticateController extends AbstractController
{
    private const array TARGETS = [
        'passkeys' => 'criticalmass_user_profile_passkey_list',
        'api-tokens' => 'criticalmass_user_profile_api_token_list',
        'profile' => 'criticalmass_user_usermanagement',
    ];

    #[Route('/profile/reauthenticate/{target}', name: 'criticalmass_user_reauthenticate', requirements: ['target' => 'passkeys|api-tokens|profile'], methods: ['GET'], priority: 180)]
    public function reauthenticateAction(string $target): Response
    {
        return $this->redirectToRoute(self::TARGETS[$target]);
    }
}
