<?php declare(strict_types=1);

namespace Tests\OAuth2;

use App\OAuth2\ConnectedApps;
use App\OAuth2\ExpiredTokenPurger;
use League\Bundle\OAuth2ServerBundle\Model\AccessToken;
use League\Bundle\OAuth2ServerBundle\Model\AuthorizationCode;
use League\Bundle\OAuth2ServerBundle\Model\Client;
use League\Bundle\OAuth2ServerBundle\Model\RefreshToken;
use League\Bundle\OAuth2ServerBundle\ValueObject\Scope;

final class ExpiredTokenPurgerTest extends AbstractOAuth2FlowTestCase
{
    private const string PAST = '-2 hours';
    private const string FUTURE = '+2 weeks';

    public function testKeepsWhatAValidRefreshTokenStillNeeds(): void
    {
        $user = $this->createUser();
        $client = $this->em()->find(Client::class, $this->registerClient());
        self::assertInstanceOf(Client::class, $client);

        // Verbundene App, deren Access-Token abgelaufen ist: bleibt.
        $this->accessToken('connected', $client, $user->getUserIdentifier(), self::PAST, self::FUTURE);
        // Noch gueltig, ohne Refresh-Token: bleibt.
        $this->accessToken('current', $client, $user->getUserIdentifier(), self::FUTURE);
        // Alles abgelaufen oder ohne Refresh-Token: weg.
        $this->accessToken('expired', $client, $user->getUserIdentifier(), self::PAST, self::PAST);
        $this->accessToken('alone', $client, $user->getUserIdentifier(), self::PAST);
        // Widerrufen: weg, auch vor dem Ablauf.
        $this->accessToken('revoked', $client, $user->getUserIdentifier(), self::FUTURE, self::FUTURE, true);

        foreach (['code-open' => '+5 minutes', 'code-old' => self::PAST] as $identifier => $expiry) {
            $this->em()->persist(new AuthorizationCode($identifier, new \DateTimeImmutable($expiry), $client, $user->getUserIdentifier(), []));
        }
        $this->em()->flush();

        $purger = new ExpiredTokenPurger($this->em());

        $purger->purge(true);
        self::assertSame(['alone', 'connected', 'current', 'expired', 'revoked'], $this->identifiers(AccessToken::class, $client), 'Der Probelauf loescht nichts.');

        $purger->purge();

        self::assertSame(['connected', 'current'], $this->identifiers(AccessToken::class, $client));
        self::assertSame(['code-open'], $this->identifiers(AuthorizationCode::class, $client));

        $this->em()->clear();
        self::assertSame('connected', trim((string) $this->em()->find(RefreshToken::class, 'connected-refresh')?->getAccessToken()?->getIdentifier()));
        self::assertNull($this->em()->find(RefreshToken::class, 'expired-refresh'));
        self::assertNull($this->em()->find(RefreshToken::class, 'revoked-refresh'));
        self::assertCount(1, static::getContainer()->get(ConnectedApps::class)->findForUser($user));
    }

    public function testAConnectedAppCanStillRefreshAfterThePurge(): void
    {
        $this->client->loginUser($this->createUser(), 'user');
        $clientId = $this->registerClient();
        $token = $this->exchangeCode($clientId, $this->obtainCode($clientId));

        // Das Access-Token ist abgelaufen, das Refresh-Token nicht.
        $this->em()->getConnection()->executeStatement('UPDATE oauth2_access_token SET expiry = ? WHERE client = ?', ['2020-01-01 00:00:00', $clientId]);
        (new ExpiredTokenPurger($this->em()))->purge();
        $this->em()->clear();

        $this->client->request('POST', '/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $token['refresh_token'],
        ]);

        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
    }

    private function accessToken(string $identifier, Client $client, string $userIdentifier, string $expiry, ?string $refreshExpiry = null, bool $revoked = false): void
    {
        $accessToken = new AccessToken($identifier, new \DateTimeImmutable($expiry), $client, $userIdentifier, [new Scope('ride:read')]);
        $refreshToken = null === $refreshExpiry ? null : new RefreshToken($identifier . '-refresh', new \DateTimeImmutable($refreshExpiry), $accessToken);

        if ($revoked) {
            $accessToken->revoke();
            $refreshToken?->revoke();
        }

        $this->em()->persist($accessToken);

        if (null !== $refreshToken) {
            $this->em()->persist($refreshToken);
        }
    }

    /**
     * @param class-string $class
     *
     * @return list<string>
     */
    private function identifiers(string $class, Client $client): array
    {
        $identifiers = $this->em()->createQueryBuilder()
            ->select('t.identifier')
            ->from($class, 't')
            ->where('t.client = :client')
            ->orderBy('t.identifier')
            ->setParameter('client', $client->getIdentifier())
            ->getQuery()
            ->getSingleColumnResult();

        // CHAR(80) kommt mit Leerzeichen aufgefuellt zurueck.
        return array_values(array_map(static fn (mixed $identifier): string => trim((string) $identifier), $identifiers));
    }
}
