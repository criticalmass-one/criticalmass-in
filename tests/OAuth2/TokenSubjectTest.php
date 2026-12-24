<?php declare(strict_types=1);

namespace Tests\OAuth2;

use App\Entity\User;
use App\OAuth2\TokenSubject;
use App\Repository\UserRepository;
use League\Bundle\OAuth2ServerBundle\Entity\AccessToken as AccessTokenEntity;
use League\Bundle\OAuth2ServerBundle\Entity\Client as ClientEntity;
use League\Bundle\OAuth2ServerBundle\Entity\Scope as ScopeEntity;
use League\Bundle\OAuth2ServerBundle\Model\AccessToken;
use League\Bundle\OAuth2ServerBundle\Model\Client;
use League\Bundle\OAuth2ServerBundle\Model\RefreshToken;
use League\Bundle\OAuth2ServerBundle\Service\CredentialsRevokerInterface;
use League\Bundle\OAuth2ServerBundle\ValueObject\Scope;
use League\OAuth2\Server\CryptKey;
use League\OAuth2\Server\CryptTrait;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Die Tokens nennen das Konto nur mit einer Kennung, aus der sich nichts ablesen
 * laesst. Aeltere Tokens mit der Mailadresse laufen weiter und werden beim
 * Erneuern umgestellt.
 */
final class TokenSubjectTest extends AbstractOAuth2FlowTestCase
{
    public function testTokensDoNotContainTheEmailAddress(): void
    {
        $user = $this->createUser();
        self::assertNull($user->getWebauthnUserHandle());
        $this->client->loginUser($user, 'user');
        $clientId = $this->registerClient();

        $token = $this->exchangeCode($clientId, $this->obtainCode($clientId));
        self::assertSame(200, $this->health($token['access_token']));
        $refreshed = $this->refresh($clientId, $token['refresh_token']);
        self::assertSame(200, $this->health($refreshed['access_token']));
        $subject = 'user:' . $this->storedHandle($user);

        foreach ([$token, $refreshed] as $issued) {
            $claims = self::claimsOf($issued['access_token']);

            self::assertSame($subject, $claims['sub']);
            self::assertStringNotContainsString('@', json_encode($claims, JSON_THROW_ON_ERROR));
        }

        foreach (['oauth2_access_token', 'oauth2_authorization_code'] as $table) {
            self::assertSame([$subject], $this->em()->getConnection()->fetchFirstColumn(
                sprintf('SELECT DISTINCT useridentifier FROM %s WHERE client = ?', $table),
                [$clientId],
            ), $table);
        }
    }

    public function testTheSubjectSurvivesAnEmailChange(): void
    {
        $user = $this->createUser();
        $subject = self::subjects()->of($user);
        $user->setEmail(uniqid('oauth-new-', true) . '@example.org');
        $this->em()->flush();

        self::assertSame($subject, self::subjects()->of($user));
        self::assertSame($user->getId(), self::subjects()->find($subject)?->getId());
    }

    public function testTheSubjectIsNoIdentifierForSigningIn(): void
    {
        $user = $this->createUser();
        $subject = self::subjects()->of($user);

        self::assertNull(self::getContainer()->get(UserRepository::class)->findOneByUserIdentifier($subject));
        self::assertNull(self::subjects()->find('user:'));
        self::assertNull(self::subjects()->find('user:keine-uuid'));
    }

    public function testTokensWithTheEmailAddressKeepWorkingAndChangeOnRefresh(): void
    {
        $user = $this->createUser();
        $clientId = $this->registerClient();
        [$accessToken, $refreshToken] = $this->legacyTokens($clientId, (string) $user->getEmail());

        self::assertSame($user->getEmail(), self::claimsOf($accessToken)['sub']);
        self::assertSame(200, $this->health($accessToken));

        $refreshed = $this->refresh($clientId, $refreshToken);

        self::assertSame('user:' . $this->storedHandle($user), self::claimsOf($refreshed['access_token'])['sub']);
        self::assertSame(200, $this->health($refreshed['access_token']));
    }

    #[DataProvider('unknownAccounts')]
    public function testTokensWithoutAnAccountAskForANewConnection(string $identifier): void
    {
        $clientId = $this->registerClient();
        [$accessToken, $refreshToken] = $this->legacyTokens($clientId, $identifier);

        self::assertSame(401, $this->health($accessToken));

        if (TokenSubject::isSubject($identifier)) {
            return;
        }

        $this->client->request('POST', '/token', ['grant_type' => 'refresh_token', 'client_id' => $clientId, 'refresh_token' => $refreshToken]);
        self::assertSame(400, $this->client->getResponse()->getStatusCode());
        self::assertSame('invalid_grant', json_decode((string) $this->client->getResponse()->getContent(), true)['error']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unknownAccounts(): iterable
    {
        yield 'Mailadresse' => ['niemand@example.org'];
        yield 'Kennung' => ['user:11111111-2222-4333-8444-555555555555'];
    }

    public function testTokensWithTheEmailAddressAreListedAndRevoked(): void
    {
        $user = $this->createUser();
        $this->client->loginUser($user, 'user');
        $clientId = $this->registerClient();
        [$accessToken] = $this->legacyTokens($clientId, (string) $user->getEmail());
        $current = $this->exchangeCode($clientId, $this->obtainCode($clientId));

        $entry = $this->client->request('GET', '/profile/connected-apps')->filter('#connected-app-' . $clientId);
        self::assertCount(1, $entry);
        $this->client->submit($entry->selectButton('Widerrufen')->form());

        self::assertSame(401, $this->health($accessToken));
        self::assertSame(401, $this->health($current['access_token']));
    }

    public function testRevokingAnAccountCoversOldAndNewTokens(): void
    {
        $user = $this->createUser();
        $this->client->loginUser($user, 'user');
        $clientId = $this->registerClient();
        [$accessToken] = $this->legacyTokens($clientId, (string) $user->getEmail());
        $current = $this->exchangeCode($clientId, $this->obtainCode($clientId));

        // Der Handle ist erst waehrend der Zustimmung entstanden.
        $stored = $this->em()->find(User::class, $user->getId());
        self::assertInstanceOf(User::class, $stored);
        self::getContainer()->get(CredentialsRevokerInterface::class)->revokeCredentialsForUser($stored);
        $this->em()->clear();

        self::assertSame(401, $this->health($accessToken));
        self::assertSame(401, $this->health($current['access_token']));
    }

    private static function subjects(): TokenSubject
    {
        return self::getContainer()->get(TokenSubject::class);
    }

    private function storedHandle(User $user): string
    {
        return (string) $this->em()->getConnection()->fetchOne('SELECT webauthnuserhandle FROM app_user WHERE id = ?', [$user->getId()]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function claimsOf(string $accessToken): array
    {
        return json_decode((string) base64_decode(strtr(explode('.', $accessToken)[1], '-_', '+/')), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    private function refresh(string $clientId, string $refreshToken): array
    {
        $this->client->request('POST', '/token', ['grant_type' => 'refresh_token', 'client_id' => $clientId, 'refresh_token' => $refreshToken]);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Tokens, wie sie der Server mit dieser Kennung ausgestellt haette.
     *
     * @return array{string, string} Access- und Refresh-Token
     */
    private function legacyTokens(string $clientId, string $identifier): array
    {
        $client = $this->em()->find(Client::class, $clientId);
        self::assertInstanceOf(Client::class, $client);

        $accessTokenId = bin2hex(random_bytes(40));
        $refreshTokenId = bin2hex(random_bytes(40));
        $expiry = new \DateTimeImmutable('+30 minutes');

        $accessToken = new AccessToken($accessTokenId, $expiry, $client, $identifier, [new Scope('ride:read')]);
        $this->em()->persist($accessToken);
        $this->em()->persist(new RefreshToken($refreshTokenId, $expiry, $accessToken));
        $this->em()->flush();

        $clientEntity = new ClientEntity();
        $clientEntity->setIdentifier($clientId);
        $scope = new ScopeEntity();
        $scope->setIdentifier('ride:read');

        $jwt = new AccessTokenEntity();
        $jwt->setIdentifier($accessTokenId);
        $jwt->setExpiryDateTime($expiry);
        $jwt->setClient($clientEntity);
        $jwt->setUserIdentifier($identifier);
        $jwt->addScope($scope);
        $jwt->setPrivateKey(new CryptKey(\dirname(__DIR__, 2) . '/config/jwt/test/private.pem', null, false));

        $crypt = new class {
            use CryptTrait;

            public function seal(string $payload, string $key): string
            {
                $this->setEncryptionKey($key);

                return $this->encrypt($payload);
            }
        };

        return [$jwt->toString(), $crypt->seal(json_encode([
            'client_id' => $clientId,
            'refresh_token_id' => $refreshTokenId,
            'access_token_id' => $accessTokenId,
            'scopes' => ['ride:read'],
            'user_id' => $identifier,
            'expire_time' => $expiry->getTimestamp(),
        ], JSON_THROW_ON_ERROR), (string) $_ENV['OAUTH_ENCRYPTION_KEY'])];
    }
}
