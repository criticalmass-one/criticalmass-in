<?php declare(strict_types=1);

namespace App\OAuth2;

use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\ScopeRepositoryInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;

/**
 * Ein Refresh mit leerer Scope-Liste bekommt nie die Scopes des Clients.
 *
 * Das ScopeRepository des Bundles ersetzt eine leere angefragte Liste durch
 * alle Scopes des Clients. Beim Code-Tausch ist das gewollt, beim Refresh
 * nicht: Hätte ein Token keine Scopes, holte ein Refresh ohne scope-Parameter
 * so alle zurück, Schreibrechte eingeschlossen. Der
 * {@see \App\EventListener\OAuth2ScopeResolveListener} stellt solche Tokens
 * nicht mehr aus; dies ist die zweite Sicherung dahinter.
 */
#[AsDecorator(decorates: 'league.oauth2_server.repository.scope')]
final readonly class RefreshScopeGuard implements ScopeRepositoryInterface
{
    public function __construct(
        #[AutowireDecorated]
        private ScopeRepositoryInterface $inner,
    ) {
    }

    public function getScopeEntityByIdentifier(string $identifier): ?ScopeEntityInterface
    {
        return $this->inner->getScopeEntityByIdentifier($identifier);
    }

    /**
     * @param ScopeEntityInterface[] $scopes
     *
     * @return list<ScopeEntityInterface>
     */
    public function finalizeScopes(
        array $scopes,
        string $grantType,
        ClientEntityInterface $clientEntity,
        string|int|null $userIdentifier = null,
        ?string $authCodeId = null,
    ): array {
        if ('refresh_token' === $grantType && [] === $scopes) {
            throw OAuthServerException::invalidScope('');
        }

        return $this->inner->finalizeScopes($scopes, $grantType, $clientEntity, $userIdentifier, $authCodeId);
    }
}
