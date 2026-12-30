<?php declare(strict_types=1);

namespace App\OAuth2;

use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;

/**
 * Codes und Refresh-Tokens tragen die Kennung des Kontos mit sich. Aeltere nennen
 * noch die Mailadresse; das neue Access-Token bekommt trotzdem die Kennung aus
 * {@see TokenSubject}, und mit ihm das neue Refresh-Token.
 */
#[AsDecorator(decorates: AccessTokenRepositoryInterface::class)]
final readonly class SubjectAccessTokenRepository implements AccessTokenRepositoryInterface
{
    public function __construct(
        #[AutowireDecorated]
        private AccessTokenRepositoryInterface $inner,
        private TokenSubject $tokenSubject,
    ) {
    }

    public function getNewToken(ClientEntityInterface $clientEntity, array $scopes, ?string $userIdentifier = null): AccessTokenEntityInterface
    {
        if (null !== $userIdentifier && '' !== $userIdentifier) {
            // Ohne Konto oder bei einem gesperrten bleibt der App nur, sich neu zu verbinden. Ein neues Token
            // endete sonst bei jedem Aufruf mit 401 und liesse sich endlos erneuern.
            $user = $this->tokenSubject->find($userIdentifier);

            if (null === $user || $user->isBlocked()) {
                throw OAuthServerException::invalidGrant();
            }

            $userIdentifier = $this->tokenSubject->of($user);
        }

        return $this->inner->getNewToken($clientEntity, $scopes, $userIdentifier);
    }

    public function persistNewAccessToken(AccessTokenEntityInterface $accessTokenEntity): void
    {
        $this->inner->persistNewAccessToken($accessTokenEntity);
    }

    public function revokeAccessToken(string $tokenId): void
    {
        $this->inner->revokeAccessToken($tokenId);
    }

    public function isAccessTokenRevoked(string $tokenId): bool
    {
        return $this->inner->isAccessTokenRevoked($tokenId);
    }
}
