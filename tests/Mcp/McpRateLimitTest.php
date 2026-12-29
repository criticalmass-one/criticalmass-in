<?php declare(strict_types=1);

namespace Tests\Mcp;

use App\EventSubscriber\McpRateLimitSubscriber;

final class McpRateLimitTest extends AbstractMcpTestCase
{
    public function testRequestsAreLimitedPerToken(): void
    {
        $token = $this->obtainAccessToken('ride:read');
        $other = $this->obtainAccessToken('ride:read');

        self::assertSame(200, $this->ping($token));
        $this->drain('limiter.mcp_token', 'token-' . self::tokenId($token), 119);

        $this->assertRejected($token);
        $response = $this->client->getResponse();
        self::assertGreaterThan(0, (int) $response->headers->get('Retry-After'));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('2.0', $payload['jsonrpc']);
        self::assertSame(-32000, $payload['error']['code']);

        self::assertSame(200, $this->ping($other), 'Ein anderes Token hat seinen eigenen Eimer.');
    }

    public function testRequestsAreLimitedPerAccountAcrossTokens(): void
    {
        $first = $this->obtainAccessToken('ride:read');
        $second = $this->obtainAccessToken('ride:read');

        // Nach einem Neuaufbau der Datenbank wiederholen sich die IDs, der Zaehler bleibt.
        static::getContainer()->get('limiter.mcp_account')->create('user-' . $this->user->getId())->reset();

        self::assertSame(200, $this->ping($first));
        $this->drain('limiter.mcp_account', 'user-' . $this->user->getId(), 239);

        $this->assertRejected($first);
        $this->assertRejected($second);
    }

    public function testRequestsWithoutATokenAreRejectedBeforeCounting(): void
    {
        $this->client->catchExceptions(true);

        self::assertSame(401, $this->ping('ungueltig'));
    }

    public function testTheListedRoutesExist(): void
    {
        $routes = static::getContainer()->get('router')->getRouteCollection();

        foreach (McpRateLimitSubscriber::ROUTES as $name) {
            self::assertNotNull($routes->get($name), $name);
        }

        foreach ($routes as $name => $route) {
            if (str_starts_with($route->getPath(), '/mcp')) {
                self::assertContains($name, McpRateLimitSubscriber::ROUTES);
            }
        }
    }

    /**
     * Der Eimer fuellt sich waehrend des Tests nach; auf einem langsamen Rechner
     * kommen deshalb noch einzelne Anfragen durch.
     */
    private function assertRejected(string $token): void
    {
        for ($i = 0; $i < 10 && 429 !== $this->ping($token); ++$i) {
        }

        self::assertSame(429, $this->client->getResponse()->getStatusCode());
    }

    private function ping(string $token): int
    {
        $this->client->request('POST', '/mcp', [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
            'CONTENT_TYPE' => 'application/json',
        ], '{"jsonrpc":"2.0","id":1,"method":"ping"}');

        return $this->client->getResponse()->getStatusCode();
    }

    /**
     * Eine Marke weniger als der Eimer fasst: Leer ist er nur, wenn die Anfrage davor
     * gezaehlt wurde.
     */
    private function drain(string $service, string $key, int $tokens): void
    {
        self::assertTrue(static::getContainer()->get($service)->create($key)->consume($tokens)->isAccepted(), $service);
    }

    private static function tokenId(string $accessToken): string
    {
        return json_decode((string) base64_decode(strtr(explode('.', $accessToken)[1], '-_', '+/')), true, 512, JSON_THROW_ON_ERROR)['jti'];
    }
}
