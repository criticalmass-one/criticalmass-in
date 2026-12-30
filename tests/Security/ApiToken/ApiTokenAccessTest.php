<?php declare(strict_types=1);

namespace Tests\Security\ApiToken;

use App\Entity\ApiToken;
use App\Security\ApiToken\ApiScope;
use App\Security\ApiToken\ApiTokenVariant;

final class ApiTokenAccessTest extends AbstractApiTokenTestCase
{
    public function testOnlyTheHashIsStored(): void
    {
        [$apiToken, $plainToken] = $this->createApiToken([ApiScope::TrackRead]);

        $row = $this->connection()->fetchAssociative('SELECT * FROM api_token WHERE id = ?', [$apiToken->getId()]);

        self::assertIsArray($row);
        self::assertStringNotContainsString($plainToken, (string) json_encode($row));
        self::assertSame(ApiToken::hash($plainToken), $row['token_hash']);
    }

    public function testNothingIsBlockedWhileNotEnforced(): void
    {
        [, $plainToken] = $this->createApiToken([ApiScope::TrackRead]);

        self::assertSame(200, $this->api('GET', '/api/track'));
        self::assertSame(200, $this->api('GET', '/api/track', $plainToken));
    }

    public function testEnforcedScopes(): void
    {
        $this->boot(true);
        [, $pending] = $this->createApiToken([ApiScope::TrackRead]);
        [, $tracks] = $this->createApiToken([ApiScope::TrackRead, ApiScope::PhotoRead], [ApiScope::TrackRead]);

        self::assertSame(401, $this->api('GET', '/api/track'));
        self::assertSame(403, $this->api('GET', '/api/track', $pending));
        self::assertSame(200, $this->api('GET', '/api/track', $tracks));
        self::assertSame(403, $this->api('GET', '/api/photo', $tracks), 'beantragt, aber nicht freigegeben');
        self::assertSame(403, $this->api('GET', '/api/post', $tracks), 'nie beantragt');
    }

    public function testUnknownAndRevokedTokensAreRejectedEverywhere(): void
    {
        [$apiToken, $plainToken] = $this->createApiToken([ApiScope::TrackRead], [ApiScope::TrackRead]);
        $apiToken->revoke();
        $this->em()->flush();

        self::assertSame(401, $this->api('GET', '/api/city', $plainToken));
        self::assertSame(401, $this->api('GET', '/api/city', ApiToken::PREFIX . str_repeat('0', 64)));
    }

    public function testTokensOfABlockedAccountAreRejected(): void
    {
        [, $plainToken] = $this->createApiToken([ApiScope::TrackRead], [ApiScope::TrackRead]);
        self::assertSame(200, $this->api('GET', '/api/city', $plainToken));

        $this->user(self::USER)->setBlockedAt(new \DateTimeImmutable());
        $this->em()->flush();

        self::assertSame(401, $this->api('GET', '/api/city', $plainToken));
    }

    public function testTokenDoesNotInheritTheRolesOfTheAccount(): void
    {
        [, $plainToken] = $this->createApiToken([ApiScope::TrackRead], [ApiScope::TrackRead], self::ADMIN);

        self::assertSame(200, $this->api('GET', '/api/track', $plainToken));
        self::assertStringNotContainsString('"username"', (string) $this->client->getResponse()->getContent());
        self::assertSame(403, $this->api('DELETE', '/api/track/1', $plainToken), 'ohne Schreibrecht');
    }

    public function testApprovalNeverExceedsTheRequest(): void
    {
        [$apiToken] = $this->createApiToken([ApiScope::TrackRead], [ApiScope::TrackRead, ApiScope::PostRead]);

        self::assertSame([ApiScope::TrackRead], $apiToken->getGrantedScopes());
    }

    public function testAccessIsLoggedWithoutQueryAndWithShortenedAddress(): void
    {
        [$apiToken, $plainToken] = $this->createApiToken([ApiScope::PhotoRead], [ApiScope::PhotoRead]);

        $this->client->setServerParameter('REMOTE_ADDR', '203.0.113.77');
        $this->api('GET', '/api/ride?centerLatitude=53.55&centerLongitude=9.99&radius=10&year=2026&month=12', $plainToken);
        $this->api('GET', '/api/track', $plainToken);

        $rows = $this->connection()->fetchAllAssociative('SELECT * FROM api_access_log WHERE api_token_id = ? ORDER BY id', [$apiToken->getId()]);

        self::assertCount(2, $rows);
        self::assertSame('/api/ride', $rows[0]['path']);
        self::assertSame('203.0.113.0', $rows[0]['ip']);
        self::assertSame(200, (int) $rows[0]['status']);
        self::assertNull($rows[0]['missing_scope']);
        self::assertSame('track:read', $rows[1]['missing_scope']);
        self::assertNotNull($this->connection()->fetchOne('SELECT last_used_at FROM api_token WHERE id = ?', [$apiToken->getId()]));
    }

    public function testAttemptsWithARevokedTokenAreLogged(): void
    {
        [$apiToken, $plainToken] = $this->createApiToken([ApiScope::TrackRead]);
        $apiToken->revoke();
        $this->em()->flush();

        $this->api('GET', '/api/city', $plainToken);

        self::assertSame(401, (int) $this->connection()->fetchOne('SELECT status FROM api_access_log WHERE api_token_id = ?', [$apiToken->getId()]));
    }

    public function testThrottledCallsAreOnlyCounted(): void
    {
        [$apiToken, $plainToken] = $this->createApiToken([ApiScope::PhotoRead], [ApiScope::PhotoRead], variant: ApiTokenVariant::ReadOnly);
        $limiter = $this->dailyLimiter($apiToken);
        $limiter->consume($limiter->consume(0)->getRemainingTokens());

        self::assertSame([429, 429], array_map(fn (string $path): int => $this->api('GET', $path, $plainToken), ['/api/ride', '/api/ride']));

        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM api_access_log WHERE api_token_id = ?', [$apiToken->getId()]));
        self::assertSame(2, (int) $this->connection()->fetchOne('SELECT SUM(hits) FROM api_access_daily WHERE api_token_id = ?', [$apiToken->getId()]));
    }

    public function testAttemptsAboveTheLimitGetNoLogEntry(): void
    {
        [$apiToken, $plainToken] = $this->createApiToken([ApiScope::TrackRead]);
        $apiToken->revoke();
        $this->em()->flush();

        for ($i = 0; $i < 30; ++$i) {
            self::assertSame(401, $this->api('GET', '/api/city', $plainToken));
        }

        self::assertSame(429, $this->api('GET', '/api/city', $plainToken));
        self::assertSame(30, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM api_access_log WHERE api_token_id = ?', [$apiToken->getId()]));

        static::getContainer()->get('limiter.api_token_failure')->create('127.0.0.1')->reset();
    }

    public function testAnonymousAccessIsOnlyCounted(): void
    {
        $this->connection()->executeStatement('DELETE FROM api_access_daily');
        $before = $this->connection()->fetchOne('SELECT COUNT(*) FROM api_access_log');

        $this->api('GET', '/api/track');
        $this->api('GET', '/api/track');

        $rows = $this->connection()->fetchAllAssociative('SELECT * FROM api_access_daily');

        self::assertCount(1, $rows);
        self::assertSame(0, (int) $rows[0]['api_token_id']);
        self::assertSame(2, (int) $rows[0]['hits']);
        self::assertSame(2, (int) $rows[0]['missing_scope']);
        self::assertSame($before, $this->connection()->fetchOne('SELECT COUNT(*) FROM api_access_log'));
    }
}
