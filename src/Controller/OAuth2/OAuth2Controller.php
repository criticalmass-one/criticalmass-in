<?php declare(strict_types=1);

namespace App\Controller\OAuth2;

use App\Criticalmass\RateLimit\ClientNetwork;
use App\OAuth2\AuthorizationConsent;
use App\OAuth2\AuthorizationErrorPage;
use App\OAuth2\TokenIssueLock;
use League\Bundle\OAuth2ServerBundle\Controller\AuthorizationController;
use League\Bundle\OAuth2ServerBundle\Controller\TokenController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Dünne App-Wrapper für die OAuth2-Endpunkte des league/oauth2-server-bundle.
 *
 * Die Bundle-Default-Routen besitzen Priority 0 und würden von den Catch-all-
 * Routen der App (`/{citySlug}`, Priority 100, und `/{citySlug}/{rideIdentifier}`)
 * verschluckt – `/token` bzw. `/authorize` würden als City-Slug interpretiert.
 * Route-Priority lässt sich in Symfony nur per Attribut setzen, daher hier mit
 * hoher Priority deklariert (analog zu /login = Priority 200) und an die
 * Bundle-Controller delegiert.
 */
final class OAuth2Controller
{
    public function __construct(
        #[Autowire(service: 'league.oauth2_server.controller.authorization')]
        private readonly AuthorizationController $authorizationController,
        #[Autowire(service: 'league.oauth2_server.controller.token')]
        private readonly TokenController $tokenController,
        private readonly TokenIssueLock $tokenIssueLock,
        private readonly AuthorizationErrorPage $errorPage,
        #[Target] private readonly RateLimiterFactoryInterface $oauth2TokenLimiter,
    ) {
    }

    #[Route('/authorize', name: 'oauth2_authorize', priority: 500)]
    public function authorize(Request $request): Response
    {
        $response = $this->authorizationController->indexAction($request);

        // Auch Fehler (etwa ein unbekannter Scope) leitet league zur Adresse des
        // Clients weiter. Dorthin geht es erst nach der Consent-Seite.
        if ($response->isRedirection() && !$request->attributes->getBoolean(AuthorizationConsent::DECIDED_ATTRIBUTE)) {
            return $this->errorPage->render('Die Anfrage dieser App ist ungültig. Bitte starte die Verbindung in der App neu.');
        }

        return $response;
    }

    #[Route('/token', name: 'oauth2_token', methods: ['POST'], priority: 500)]
    public function token(Request $request): Response
    {
        // Vor der Sperre und vor jeder Pruefung des Tokens; je Konto zaehlt der
        // RefreshScopeGuard.
        $limit = $this->oauth2TokenLimiter->create(ClientNetwork::of($request))->consume();

        if (!$limit->isAccepted()) {
            return new JsonResponse([
                'error' => 'too_many_requests',
                'error_description' => 'Too many token requests, try again later.',
            ], Response::HTTP_TOO_MANY_REQUESTS, [
                'Retry-After' => (string) max(1, $limit->getRetryAfter()->getTimestamp() - time()),
                'Cache-Control' => 'no-store',
            ]);
        }

        return $this->tokenIssueLock->whileIssuing(fn (): Response => $this->tokenController->indexAction($request));
    }
}
