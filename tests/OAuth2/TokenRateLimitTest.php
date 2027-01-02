<?php declare(strict_types=1);

namespace Tests\OAuth2;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * Grenzen an /token: je Netz und je Konto.
 */
final class TokenRateLimitTest extends AbstractOAuth2FlowTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->clearLimiters();
    }

    protected function tearDown(): void
    {
        $this->clearLimiters();
        parent::tearDown();
    }

    public function testRequestsPerNetworkAreLimited(): void
    {
        $this->limiter('oauth2_token')->create('127.0.0.1')->consume(600);

        $this->refresh('mcp-unbekannt', 'x');

        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
        self::assertGreaterThan(0, (int) $this->client->getResponse()->headers->get('Retry-After'));
        self::assertSame('too_many_requests', $this->error());
    }

    public function testNewTokensPerAccountAreLimitedWithoutLosingTheConnection(): void
    {
        $user = $this->createUser();
        $this->client->loginUser($user, 'user');
        $clientId = $this->registerClient();
        $token = $this->exchangeCode($clientId, $this->obtainCode($clientId));

        $limiter = $this->limiter('oauth2_token_account')->create('user-' . $user->getId());
        $limiter->consume(199);

        $this->refresh($clientId, $token['refresh_token']);
        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
        self::assertSame('too_many_requests', $this->error());
        self::assertSame(200, $this->health($token['access_token']));

        // Danach gilt dasselbe Refresh-Token noch.
        $limiter->reset();
        $this->refresh($clientId, $token['refresh_token']);
        self::assertResponseIsSuccessful();
    }

    private function refresh(string $clientId, string $refreshToken): void
    {
        $this->client->request('POST', '/token', ['grant_type' => 'refresh_token', 'client_id' => $clientId, 'refresh_token' => $refreshToken]);
    }

    private function error(): ?string
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true)['error'] ?? null;
    }

    private function limiter(string $name): RateLimiterFactory
    {
        $limiter = self::getContainer()->get('limiter.' . $name);
        self::assertInstanceOf(RateLimiterFactory::class, $limiter);

        return $limiter;
    }

    private function clearLimiters(): void
    {
        self::getContainer()->get('cache.rate_limiter')->clear();
    }
}
