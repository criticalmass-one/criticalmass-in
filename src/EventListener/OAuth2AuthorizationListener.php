<?php declare(strict_types=1);

namespace App\EventListener;

use App\Entity\User;
use App\OAuth2\AuthorizationConsent;
use App\OAuth2\OAuthScope;
use League\Bundle\OAuth2ServerBundle\Event\AuthorizationRequestResolveEvent;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

/**
 * Rendert beim Authorization-Code-Flow die Consent-Seite und löst die
 * Autorisierung anhand der vom OAuth2ConsentController in der Session
 * hinterlegten Entscheidung auf.
 *
 * Eine Entscheidung gilt nur für genau die Anfrage, für die die Seite gezeigt
 * wurde (Client, redirect_uri, Scopes, state, code_challenge, Nutzer), und nur
 * einmal; siehe {@see AuthorizationConsent}.
 */
#[AsEventListener(event: 'league.oauth2_server.event.authorization_request_resolve')]
final class OAuth2AuthorizationListener
{
    public function __construct(
        private readonly Environment $twig,
        private readonly RequestStack $requestStack,
        private readonly AuthorizationConsent $consent,
        private readonly Security $security,
    ) {
    }

    public function __invoke(AuthorizationRequestResolveEvent $event): void
    {
        $request = $this->requestStack->getCurrentRequest();

        if (null === $request) {
            return;
        }

        // Tokens tragen die Mailadresse als Kennung. Ein Konto ohne Adresse
        // (alte Facebook-/Strava-Konten) teilte sie mit allen anderen solchen
        // Konten; der Mcp-Zugang liefe ohnehin ins Leere.
        $user = $event->getUser();

        if ($user instanceof User && !$user->hasMailLogin()) {
            $event->resolveAuthorization(false);

            return;
        }

        $session = $request->getSession();
        $client = $event->getClient();
        $scopes = array_map(strval(...), $event->getScopes());

        $fingerprint = $this->consent->fingerprint(
            $client->getIdentifier(),
            $event->getRedirectUri(),
            $scopes,
            $event->getState(),
            $event->getCodeChallenge(),
            $user->getUserIdentifier(),
        );

        $decision = $this->consent->takeDecision($session, $fingerprint);

        if (null !== $decision) {
            $event->resolveAuthorization($decision);

            return;
        }

        $readScopes = [];
        $writeScopes = [];

        foreach ($scopes as $scope) {
            $known = OAuthScope::tryFrom($scope);
            $label = $known?->label() ?? $scope;

            if (null !== $known && $known->isWrite()) {
                $writeScopes[$scope] = $label;
            } else {
                $readScopes[$scope] = $label;
            }
        }

        // Schreib-Werkzeuge gibt es nur fuer Administratoren (McpController);
        // nur ihnen wird die Freigabe ueberhaupt angeboten.
        $offerWrite = [] !== $writeScopes && $this->security->isGranted('ROLE_ADMIN');

        $requestId = $this->consent->storePending($session, $fingerprint, $request->query->all(), $offerWrite);

        $redirectUri = $event->getRedirectUri() ?? (string) ($client->getRedirectUris()[0] ?? '');

        $html = $this->twig->render('OAuth2/consent.html.twig', [
            'client' => $client,
            'request_id' => $requestId,
            'read_scopes' => $readScopes,
            'write_scopes' => $offerWrite ? $writeScopes : [],
            'redirect_host' => self::hostOf($redirectUri),
            'redirect_uri' => $redirectUri,
        ]);

        $response = new Response($html);
        $response->headers->set('Cache-Control', 'no-store, private');

        $event->setResponse($response);
    }

    private static function hostOf(string $uri): string
    {
        $host = parse_url($uri, PHP_URL_HOST);

        if (!is_string($host) || '' === $host) {
            return $uri;
        }

        $port = parse_url($uri, PHP_URL_PORT);

        return mb_strtolower($host) . (is_int($port) ? ':' . $port : '');
    }
}
