<?php declare(strict_types=1);

namespace Tests\OAuth2;

use App\OAuth2\OAuthScope;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Verifiziert die für MCP-Connectoren nötigen Discovery- und
 * Registrierungs-Endpunkte (RFC 9728 / 8414 / 7591).
 */
final class OAuth2DiscoveryTest extends WebTestCase
{
    /**
     * Die Drosseln merken sich ihren Stand im Test-Cache; jede Methode beginnt
     * mit vollen Eimern.
     */
    private function resetLimiters(): void
    {
        static::getContainer()->get('limiter.oauth2_register')->create('ip-127.0.0.1')->reset();
        static::getContainer()->get('limiter.oauth2_register_daily')->create('127.0.0.1')->reset();
        static::getContainer()->get('limiter.oauth2_register_daily_wide')->create('127.0.0.0/24')->reset();
        static::getContainer()->get('limiter.oauth2_register_global')->create('global')->reset();
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function register(KernelBrowser $client, array $metadata): Response
    {
        $client->request('POST', '/oauth2/register', [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], json_encode($metadata, JSON_THROW_ON_ERROR));

        return $client->getResponse();
    }

    public function testProtectedResourceMetadataIsPublic(): void
    {
        $client = static::createClient();
        $client->request('GET', '/.well-known/oauth-protected-resource');

        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true);

        self::assertIsArray($data);
        self::assertStringEndsWith('/mcp', $data['resource']);
        self::assertSame([rtrim($data['resource'], '/mcp')], $data['authorization_servers']);
        self::assertSame(OAuthScope::values(), $data['scopes_supported']);
        self::assertSame(['header'], $data['bearer_methods_supported']);
    }

    public function testAuthorizationServerMetadataIsPublic(): void
    {
        $client = static::createClient();
        $client->request('GET', '/.well-known/oauth-authorization-server');

        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true);

        self::assertIsArray($data);
        self::assertStringEndsWith('/authorize', $data['authorization_endpoint']);
        self::assertStringEndsWith('/token', $data['token_endpoint']);
        self::assertStringEndsWith('/oauth2/register', $data['registration_endpoint']);
        self::assertSame(['code'], $data['response_types_supported']);
        self::assertContains('authorization_code', $data['grant_types_supported']);
        self::assertSame(['S256'], $data['code_challenge_methods_supported']);
    }

    public function testDynamicClientRegistrationCreatesPublicClient(): void
    {
        $client = static::createClient();
        $this->resetLimiters();
        $client->request('POST', '/oauth2/register', [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], json_encode([
            'client_name' => 'Claude Connector',
            'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
            'scope' => 'ride:read track:read',
        ], JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(201);
        $data = json_decode((string) $client->getResponse()->getContent(), true);

        self::assertIsArray($data);
        self::assertStringStartsWith('mcp_', $data['client_id']);
        self::assertSame('none', $data['token_endpoint_auth_method']);
        self::assertSame(['https://claude.ai/api/mcp/auth_callback'], $data['redirect_uris']);
        self::assertSame('ride:read track:read', $data['scope']);
        self::assertContains('refresh_token', $data['grant_types']);
    }

    public function testDynamicClientRegistrationRejectsMissingRedirectUri(): void
    {
        $client = static::createClient();
        $this->resetLimiters();
        $client->request('POST', '/oauth2/register', [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], json_encode(['client_name' => 'Broken'], JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(400);
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertSame('invalid_redirect_uri', $data['error']);
    }

    /**
     * So registriert sich Claude Code (Loopback) bzw. ein Client ohne scope:
     * Das muss weiter gehen (Fund F5, MCP-Connectoren nicht brechen).
     */
    public function testLoopbackRedirectAndDefaultScopesAreAccepted(): void
    {
        $client = static::createClient();
        $this->resetLimiters();

        foreach (['http://localhost:33418/callback', 'http://127.0.0.1:8080/cb', 'http://[::1]:9000/cb'] as $uri) {
            $response = $this->register($client, ['client_name' => 'Claude Code', 'redirect_uris' => [$uri]]);
            self::assertSame(201, $response->getStatusCode(), $uri . ': ' . $response->getContent());

            $data = json_decode((string) $response->getContent(), true);
            self::assertSame(implode(' ', OAuthScope::values()), $data['scope']);
        }
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidRedirectUris(): iterable
    {
        yield 'http to a public host' => ['http://evil.example/cb'];
        yield 'fragment' => ['https://claude.ai/cb#frag'];
        yield 'credentials' => ['https://claude.ai@evil.example/cb'];
        yield 'custom scheme' => ['javascript://claude.ai/%0aalert(1)'];
        yield 'relative' => ['/callback'];
        yield 'not a string' => [['https://claude.ai/cb']];
        yield 'too long' => ['https://claude.ai/' . str_repeat('a', 600)];
        yield 'whitespace' => ['https://claude.ai/c b'];
    }

    #[DataProvider('invalidRedirectUris')]
    public function testInvalidRedirectUrisAreRejected(mixed $uri): void
    {
        $client = static::createClient();
        $this->resetLimiters();

        $response = $this->register($client, ['client_name' => 'X', 'redirect_uris' => [$uri]]);

        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('invalid_redirect_uri', json_decode((string) $response->getContent(), true)['error']);
    }

    public function testNumberOfRedirectUrisIsLimited(): void
    {
        $client = static::createClient();
        $this->resetLimiters();

        $uris = array_map(static fn (int $i): string => 'https://claude.ai/cb' . $i, range(1, 6));
        $response = $this->register($client, ['redirect_uris' => $uris]);

        self::assertSame(400, $response->getStatusCode());
    }

    public function testClientNameIsCleanedAndShortened(): void
    {
        $client = static::createClient();
        $this->resetLimiters();

        $response = $this->register($client, [
            'client_name' => "  Claude\u{0000}\n  " . str_repeat('x', 500),
            'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
        ]);

        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $name = json_decode((string) $response->getContent(), true)['client_name'];
        self::assertStringStartsWith('Claude x', $name);
        self::assertSame(100, mb_strlen($name));
    }

    public function testInvalidJsonIsRejected(): void
    {
        $client = static::createClient();
        $this->resetLimiters();

        $client->request('POST', '/oauth2/register', [], [], ['CONTENT_TYPE' => 'application/json'], '{nope');

        self::assertSame(400, $client->getResponse()->getStatusCode());
    }

    public function testRegistrationIsRateLimitedPerIp(): void
    {
        $client = static::createClient();
        $this->resetLimiters();

        $metadata = ['client_name' => 'Flood', 'redirect_uris' => ['https://claude.ai/cb']];

        for ($i = 0; $i < 20; ++$i) {
            self::assertSame(201, $this->register($client, $metadata)->getStatusCode());
        }

        $response = $this->register($client, $metadata);
        self::assertSame(429, $response->getStatusCode());
        self::assertTrue($response->headers->has('Retry-After'));

        $this->resetLimiters();
    }

    private function sharedRegistrationsLeft(): int
    {
        return static::getContainer()->get('limiter.oauth2_register_global')->create('global')->consume(0)->getRemainingTokens();
    }

    public function testRejectedRegistrationsDoNotUseUpTheSharedLimit(): void
    {
        $client = static::createClient();
        $this->resetLimiters();
        $before = $this->sharedRegistrationsLeft();

        self::assertSame(400, $this->register($client, ['client_name' => 'X'])->getStatusCode());
        self::assertSame(400, $this->register($client, ['redirect_uris' => ['http://evil.example/cb']])->getStatusCode());
        self::assertSame($before, $this->sharedRegistrationsLeft());

        self::assertSame(201, $this->register($client, ['redirect_uris' => ['https://claude.ai/cb']])->getStatusCode());
        self::assertSame($before - 1, $this->sharedRegistrationsLeft());

        $this->resetLimiters();
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function dailyNetworkLimits(): iterable
    {
        yield 'je Netz' => ['oauth2_register_daily', '127.0.0.1', 100];
        yield 'je groesserem Netz' => ['oauth2_register_daily_wide', '127.0.0.0/24', 200];
    }

    #[DataProvider('dailyNetworkLimits')]
    public function testOneNetworkCannotFillTheSharedLimit(string $name, string $key, int $limit): void
    {
        $client = static::createClient();
        $this->resetLimiters();
        self::assertTrue(static::getContainer()->get('limiter.' . $name)->create($key)->consume($limit)->isAccepted());
        $before = $this->sharedRegistrationsLeft();

        $response = $this->register($client, ['redirect_uris' => ['https://claude.ai/cb']]);

        self::assertSame(429, $response->getStatusCode());
        self::assertTrue($response->headers->has('Retry-After'));
        self::assertSame($before, $this->sharedRegistrationsLeft());

        $this->resetLimiters();
    }
}
