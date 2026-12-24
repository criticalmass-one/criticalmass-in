<?php declare(strict_types=1);

namespace App\EventListener;

use App\OAuth2\AuthorizationConsent;
use App\OAuth2\OAuthScope;
use League\Bundle\OAuth2ServerBundle\Event\ScopeResolveEvent;
use League\Bundle\OAuth2ServerBundle\ValueObject\Scope;
use League\OAuth2\Server\Exception\OAuthServerException;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Schreib-Scopes nie automatisch (Fund F5).
 *
 * Jeder Client darf Schreib-Scopes anfragen, und dynamisch registrierte Clients
 * bekommen sie weiter zugeteilt, damit MCP-Connectoren, die alle Scopes aus
 * den Metadaten anfragen, beim Tausch des Codes nicht an invalid_scope
 * scheitern. Im Token landen sie aber nur, wenn ein Administrator sie auf der
 * Consent-Seite einzeln freigegeben hat. Die übrigen fallen hier weg, ohne
 * Fehler: der Client bekommt ein Token mit den verbleibenden Scopes.
 *
 * Die Freigabe gilt nur für den Code der Anfrage, bei der der Haken gesetzt
 * wurde: der code_verifier des Token-Requests muss zu ihrer code_challenge
 * passen.
 *
 * Bleibt nach dem Filtern kein Scope übrig, scheitert der Tausch mit
 * invalid_scope. Ein Token mit leerer Scope-Liste darf nie entstehen: beim
 * Refresh ohne scope-Parameter fiele league sonst auf alle Scopes des Clients
 * zurück, Schreibrechte eingeschlossen (siehe auch
 * {@see \App\OAuth2\RefreshScopeGuard}).
 *
 * Nur beim Authorization-Code-Grant. Ein Refresh kann keine Scopes
 * hinzufügen, die das ursprüngliche Token nicht hatte.
 */
#[AsEventListener(event: 'league.oauth2_server.event.scope_resolve')]
final class OAuth2ScopeResolveListener
{
    public function __construct(
        private readonly AuthorizationConsent $consent,
        private readonly RequestStack $requestStack,
    ) {
    }

    public function __invoke(ScopeResolveEvent $event): void
    {
        if ('authorization_code' !== (string) $event->getGrant()) {
            return;
        }

        $scopes = $event->getScopes();
        $hasWrite = false;

        foreach ($scopes as $scope) {
            if (self::isWrite($scope)) {
                $hasWrite = true;
                break;
            }
        }

        if (!$hasWrite) {
            return;
        }

        $userIdentifier = $event->getUserIdentifier();
        $codeVerifier = $this->requestStack->getCurrentRequest()?->request->get('code_verifier');

        $grantedWriteScopes = null === $userIdentifier ? [] : $this->consent->consumeWriteGrant(
            $event->getClient()->getIdentifier(),
            (string) $userIdentifier,
            is_string($codeVerifier) ? $codeVerifier : null,
        );

        $grantedScopes = array_values(array_filter(
            $scopes,
            static fn (Scope $scope): bool => !self::isWrite($scope) || in_array((string) $scope, $grantedWriteScopes, true),
        ));

        if ([] === $grantedScopes) {
            throw OAuthServerException::invalidScope(implode(' ', array_map(strval(...), $scopes)));
        }

        $event->setScopes(...$grantedScopes);
    }

    private static function isWrite(Scope $scope): bool
    {
        // Unbekannte Scopes vorsichtshalber wie Schreibrechte behandeln.
        return OAuthScope::tryFrom((string) $scope)?->isWrite() ?? true;
    }
}
