<?php declare(strict_types=1);

namespace App\Controller\Profile;

use App\Controller\AbstractController;
use App\Entity\User;
use App\OAuth2\ConnectedApps;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * „Verbundene Apps“: Clients (etwa MCP-Connectoren wie Claude), denen das
 * eigene Konto per OAuth2 Zugriff erteilt hat, mit Widerruf (Fund F5).
 *
 * Ansehen und Widerrufen gehen auch mit Remember-me, wie bei den API-Tokens:
 * Widerrufen nimmt nur Zugang weg.
 */
#[IsGranted('ROLE_USER')]
class ConnectedAppsController extends AbstractController
{
    #[Route('/profile/connected-apps', name: 'criticalmass_user_profile_connected_apps', methods: ['GET'], priority: 180)]
    public function listAction(#[CurrentUser] User $user, ConnectedApps $connectedApps): Response
    {
        $response = $this->render('ConnectedApps/list.html.twig', [
            'apps' => $connectedApps->findForUser($user),
        ]);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    #[Route(
        '/profile/connected-apps/{clientId}/revoke',
        name: 'criticalmass_user_profile_connected_apps_revoke',
        requirements: ['clientId' => '[A-Za-z0-9_\-]{1,32}'],
        methods: ['POST'],
        priority: 180,
    )]
    public function revokeAction(
        Request $request,
        string $clientId,
        #[CurrentUser] User $user,
        ConnectedApps $connectedApps,
    ): Response {
        if (!$this->isCsrfTokenValid('oauth_app_revoke_' . $clientId, $request->request->getString('_token'))) {
            $this->addFlash('danger', 'Das Formular war abgelaufen. Bitte noch einmal versuchen.');

            return $this->redirectToRoute('criticalmass_user_profile_connected_apps');
        }

        if ($connectedApps->revoke($user, $clientId) > 0) {
            $this->addFlash('success', 'Der Zugriff ist widerrufen.');
        }

        return $this->redirectToRoute('criticalmass_user_profile_connected_apps');
    }
}
