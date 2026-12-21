<?php declare(strict_types=1);

namespace App\EventListener;

use App\OAuth2\AuthorizationConsent;
use App\OAuth2\OAuthScope;
use League\Bundle\OAuth2ServerBundle\Event\ScopeResolveEvent;
use League\Bundle\OAuth2ServerBundle\ValueObject\Scope;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Schreib-Scopes nie automatisch (Fund F5).
 *
 * Jeder Client darf Schreib-Scopes anfragen, und dynamisch registrierte Clients
 * bekommen sie weiter zugeteilt, damit MCP-Connectoren, die alle Scopes aus
 * den Metadaten anfragen, beim Tausch des Codes nicht an invalid_scope
 * scheitern. Im Token landen sie aber nur, wenn ein Administrator sie auf der
 * Consent-Seite ausdrücklich freigegeben hat. Sonst fallen sie hier weg, ohne
 * Fehler: der Client bekommt ein Token mit den Lese-Scopes.
 *
 * Nur beim Authorization-Code-Grant. Ein Refresh kann ohnehin keine Scopes
 * hinzufügen, die das ursprüngliche Token nicht hatte.
 */
#[AsEventListener(event: 'league.oauth2_server.event.scope_resolve')]
final class OAuth2ScopeResolveListener
{
    public function __construct(
        private readonly AuthorizationConsent $consent,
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

        if (null !== $userIdentifier
            && $this->consent->consumeWriteGrant($event->getClient()->getIdentifier(), (string) $userIdentifier)) {
            return;
        }

        $event->setScopes(...array_values(array_filter($scopes, static fn (Scope $scope): bool => !self::isWrite($scope))));
    }

    private static function isWrite(Scope $scope): bool
    {
        // Unbekannte Scopes vorsichtshalber wie Schreibrechte behandeln.
        return OAuthScope::tryFrom((string) $scope)?->isWrite() ?? true;
    }
}
