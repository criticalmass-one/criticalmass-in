<?php declare(strict_types=1);

namespace App\Controller\OAuth2;

use App\Entity\User;
use App\OAuth2\AuthorizationConsent;
use App\OAuth2\TokenSubject;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Verarbeitet die Consent-Entscheidung des eingeloggten Users beim
 * Authorization-Code-Flow.
 *
 * Angenommen wird nur die Kennung einer zuvor angezeigten Anfrage samt
 * CSRF-Token. Zurück geht es immer an /authorize mit der beim Anzeigen
 * gespeicherten Query — nie an eine Adresse aus dem Request (Fund F4).
 */
#[IsGranted('ROLE_USER')]
final class OAuth2ConsentController extends AbstractController
{
    #[Route('/oauth2/consent', name: 'oauth2_consent', methods: ['POST'], priority: 500)]
    public function consent(Request $request, AuthorizationConsent $consent, TokenSubject $tokenSubject): Response
    {
        $requestId = $request->request->getString('request_id');

        if ('' === $requestId || !$this->isCsrfTokenValid('oauth2_consent_' . $requestId, $request->request->getString('_token'))) {
            throw new BadRequestHttpException('Invalid consent request.');
        }

        $session = $request->getSession();
        $pending = $consent->takePending($session, $requestId);

        if (null === $pending) {
            // Abgelaufen (30 Minuten), schon benutzt oder von neueren Anfragen
            // verdrängt: kein Weg zurück zum Client, also eine verständliche Seite.
            $response = $this->render('OAuth2/error.html.twig', [
                'message' => 'Diese Anfrage ist abgelaufen. Bitte starte die Verbindung in der App neu.',
            ]);
            $response->setStatusCode(Response::HTTP_BAD_REQUEST);
            $response->headers->set('Cache-Control', 'no-store, private');

            return $response;
        }

        $approved = 'approve' === $request->request->getString('consent');

        $consent->recordDecision($session, $pending['fingerprint'], $approved);

        $user = $this->getUser();
        $query = $pending['query'];
        $clientId = $query['client_id'] ?? null;

        if ($user instanceof User && is_string($clientId)) {
            // Unter dieser Kennung loest der Token-Request die Freigabe ein.
            $subject = $tokenSubject->of($user);
            // Gebunden an die code_challenge genau dieser Anfrage.
            $codeChallenge = is_string($query['code_challenge'] ?? null) ? $query['code_challenge'] : null;
            $codeChallengeMethod = is_string($query['code_challenge_method'] ?? null) ? $query['code_challenge_method'] : null;

            // Nur, was auf der Seite zur Wahl stand.
            $writeScopes = $approved && $this->isGranted('ROLE_ADMIN')
                ? array_values(array_filter(
                    (array) $pending['write'],
                    static fn (mixed $scope): bool => \in_array($scope, $request->request->all('write_scopes'), true),
                ))
                : [];

            if ([] !== $writeScopes) {
                $consent->grantWriteScopes($clientId, $subject, $codeChallenge, $codeChallengeMethod, $writeScopes);
            } else {
                $consent->revokeWriteGrant($clientId, $subject, $codeChallenge, $codeChallengeMethod);
            }
        }

        return $this->redirectToRoute('oauth2_authorize', $pending['query']);
    }
}
