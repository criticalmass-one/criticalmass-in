<?php declare(strict_types=1);

namespace Tests\Security\ApiToken;

use App\Entity\ApiToken;
use App\Security\ApiToken\ApiScope;
use App\Security\ApiToken\ApiTokenVariant;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Das API-Token als Parameter (?token=cm_…), mit und ohne Lesesperre.
 */
final class ApiTokenQueryTest extends AbstractApiTokenTestCase
{
    private const string SERVICE_TOKEN = 'test-service-token';
    private const string RIDES = '/api/ride?centerLongitude=9.9937&centerLatitude=53.5511&radius=20&year=2031&month=3';

    protected function boot(bool $enforced): void
    {
        parent::boot($enforced);

        // Die Zaehler ueberdauern den Lauf (var/cache/test).
        foreach (['api_read', 'api_write', 'api_token_failure'] as $name) {
            static::getContainer()->get('limiter.' . $name)->create('127.0.0.1')->reset();
        }
    }

    protected function tearDown(): void
    {
        static::getContainer()->get('limiter.api_token_failure')->create('127.0.0.1')->reset();

        parent::tearDown();
    }

    /**
     * @param list<ApiScope>      $requested
     * @param list<ApiScope>|null $granted
     *
     * @return array{ApiToken, string}
     */
    private function queryToken(array $requested, ?array $granted = null): array
    {
        return $this->createApiToken($requested, $granted, variant: ApiTokenVariant::ReadOnly);
    }

    /** @param array<string, string> $server */
    private function send(string $path, array $server = [], string $method = 'GET'): int
    {
        $this->client->request($method, $path, [], [], $server);

        return $this->client->getResponse()->getStatusCode();
    }

    private function with(string $path, string $token): string
    {
        return $path . (str_contains($path, '?') ? '&' : '?') . 'token=' . $token;
    }

    /** Fehlerseiten zeigen im Test den Aufrufstapel samt Testcode, der bleibt aussen vor. */
    private function content(): ?string
    {
        $response = $this->client->getResponse();

        return str_starts_with((string) $response->headers->get('Content-Type'), 'text/html') ? null : (string) $response->getContent();
    }

    /** Die Antwort ohne die Zeilen des Aufrufstapels, die den Aufruf aus dem Test zeigen. */
    private function answer(): string
    {
        return implode("\n", preg_grep('/AbstractBrowser|ApiTokenQueryTest/', explode("\n", (string) $this->client->getResponse()), \PREG_GREP_INVERT) ?: []);
    }

    private function assertNotCached(): void
    {
        $headers = $this->client->getResponse()->headers;

        self::assertSame('no-store, private', $headers->get('Cache-Control'));
        self::assertSame('no-referrer', $headers->get('Referrer-Policy'));
        self::assertFalse($headers->has('Expires'));
    }

    private function assertRejected(string $message = ''): void
    {
        self::assertSame(401, $this->client->getResponse()->getStatusCode(), $message);
        self::assertSame('Bearer error="invalid_token"', $this->client->getResponse()->headers->get('WWW-Authenticate'), $message);
        $this->assertNotCached();
    }

    public function testTheParameterAnswersLikeTheHeader(): void
    {
        foreach ([false, true] as $enforced) {
            $this->boot($enforced);
            [, $token] = $this->queryToken([ApiScope::RideRead, ApiScope::CityRead], [ApiScope::RideRead]);

            foreach (['/api/ride?size=3', '/api/ride?size=3&extended=true', '/api/city', '/api/cycles', '/api/hamburg/current', '/api/gibt-es-nicht', '/api/ride?size=abc', self::RIDES] as $path) {
                $header = [$this->api('GET', $path, $token), $this->content()];

                self::assertSame($header, [$this->send($this->with($path, $token)), $this->content()], $path);
                $this->assertNotCached();
                self::assertSame($header[0], $this->send($this->with($path, $token), method: 'HEAD'), $path);
            }

            self::assertSame(200, $this->send($this->with('/api/ride', $token)));
            self::assertSame($enforced ? 403 : 200, $this->send($this->with('/api/city', $token)), 'beantragt, nicht freigegeben');
        }
    }

    public function testTheParameterRaisesTheListLimitLikeTheHeader(): void
    {
        [, $token] = $this->queryToken([ApiScope::SocialNetworkRead], [ApiScope::SocialNetworkRead]);
        $path = '/api/socialnetwork-profiles?size=20000';

        self::assertSame(200, $this->send($path));
        self::assertSame(1000, json_decode((string) $this->client->getResponse()->getContent(), true)['meta']['size']);
        self::assertSame(200, $this->send($this->with($path, $token)));
        self::assertSame(10000, json_decode((string) $this->client->getResponse()->getContent(), true)['meta']['size']);
    }

    /** @return iterable<string, array{string}> */
    public static function badTokens(): iterable
    {
        $unknown = ApiToken::PREFIX . str_repeat('0', 64);

        yield 'unbekannt' => ['token=' . $unknown];
        yield 'leer' => ['token='];
        yield 'ohne Wert' => ['token'];
        yield 'anderer Vorsatz' => ['token=abc'];
        yield 'Dienst-Token' => ['token=' . self::SERVICE_TOKEN];
        yield 'doppelt' => ['token=%1$s&token=%1$s'];
        yield 'doppelt, ein Name kodiert' => ['token=%1$s&%%74oken=%1$s'];
        yield 'Liste' => ['token[]=%1$s'];
        yield 'Liste mit Schluessel' => ['token[a]=%1$s'];
        yield 'Liste und einzeln' => ['token[]=%1$s&token=%1$s'];
        yield 'Leerzeichen am Ende' => ['token=%1$s%%20'];
    }

    #[DataProvider('badTokens')]
    public function testABadTokenIsNeverAnonymous(string $query): void
    {
        foreach ([false, true] as $enforced) {
            $this->boot($enforced);
            [, $token] = $this->queryToken(ApiScope::cases(), ApiScope::cases());

            foreach (['/api/ride?', '/api/city?', self::RIDES . '&'] as $path) {
                $this->send($path . sprintf($query, $token));
                $this->assertRejected($path);
            }
        }
    }

    public function testARevokedTokenIsRejectedAndLogged(): void
    {
        [$apiToken, $token] = $this->queryToken([ApiScope::RideRead], [ApiScope::RideRead]);
        $apiToken->revoke();
        $this->em()->flush();

        $this->send($this->with(self::RIDES, $token));

        $this->assertRejected();
        self::assertSame(401, (int) $this->connection()->fetchOne('SELECT status FROM api_access_log WHERE api_token_id = ?', [$apiToken->getId()]));
    }

    public function testTheHeaderWins(): void
    {
        foreach ([false, true] as $enforced) {
            $this->boot($enforced);
            [, $token] = $this->queryToken([ApiScope::RideRead], [ApiScope::RideRead]);
            $unknown = ApiToken::PREFIX . str_repeat('0', 64);

            self::assertSame(200, $this->api('GET', $this->with('/api/ride', $unknown), $token));
            $this->assertNotCached();
            self::assertSame(401, $this->api('GET', $this->with('/api/ride', $token), $unknown));
        }
    }

    public function testTheServiceTokenIsNoParameter(): void
    {
        $this->boot(true);

        foreach (['X-Criticalmass-Token', 'x-criticalmass-token', 'HTTP_X_CRITICALMASS_TOKEN'] as $name) {
            self::assertSame(401, $this->send('/api/city?' . $name . '=' . self::SERVICE_TOKEN), $name);
        }

        self::assertSame(200, $this->send('/api/city', ['HTTP_X_CRITICALMASS_TOKEN' => self::SERVICE_TOKEN]));
    }

    public function testTheServiceTokenWinsOverTheParameter(): void
    {
        $service = ['HTTP_X_CRITICALMASS_TOKEN' => self::SERVICE_TOKEN];

        foreach ([false, true] as $enforced) {
            $this->boot($enforced);
            [$apiToken, $token] = $this->queryToken([ApiScope::RideRead], [ApiScope::RideRead]);
            $this->dailyLimiter($apiToken)->consume(1000);

            foreach (['/api/ride', '/api/city'] as $path) {
                foreach ([$token, 'cm_falsch', ''] as $value) {
                    self::assertSame(200, $this->send($this->with($path, $value), $service), $path);
                    $this->assertNotCached();
                }
            }

            self::assertSame(429, $this->send($this->with('/api/ride', $token)));

            $this->send($this->with('/api/ride', 'cm_falsch'), ['HTTP_X_CRITICALMASS_TOKEN' => 'falsch']);
            $this->assertRejected('ein falsches Dienst-Token zaehlt nicht');
        }
    }

    public function testWritingNeedsTheHeader(): void
    {
        foreach ([false, true] as $enforced) {
            $this->boot($enforced);
            [$apiToken, $token] = $this->createApiToken(ApiScope::cases(), ApiScope::cases());
            $path = '/api/hamburg/gibt-es-nicht-tokenparam';

            $writes = [['POST', '/api/estimate'], ['PUT', '/api/hamburg/2031-01-01'], ['DELETE', '/api/photo/1']];

            foreach ($writes as [$method, $write]) {
                self::assertSame(401, $this->send($this->with($write, $token), method: $method), $method);
                $this->assertNotCached();
                self::assertSame(401, $this->send($this->with($write, $token), ['HTTP_X_HTTP_METHOD_OVERRIDE' => $method], 'POST'), $method);
                self::assertSame(401, $this->send($this->with($write . '?_method=' . $method, $token), method: 'POST'), $method);
            }

            self::assertSame(401, $this->send($this->with('/api/city', $token), method: 'PATCH'));
            self::assertContains($this->send($this->with('/api/city', $token), ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'GET'], 'POST'), [401, 405]);

            self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM api_access_log WHERE api_token_id = ?', [$apiToken->getId()]));
            self::assertNotSame(401, $this->api('PUT', $this->with($path, 'cm_x'), $token, []), 'mit Kopfzeile bleibt das Schreiben moeglich');
        }
    }

    public function testAReadWriteTokenIsNoParameter(): void
    {
        foreach ([false, true] as $enforced) {
            $this->boot($enforced);
            [$apiToken, $token] = $this->createApiToken([ApiScope::RideRead], [ApiScope::RideRead]);

            foreach (['/api/ride', self::RIDES] as $path) {
                $this->send($this->with($path, $token));
                $this->assertRejected($path);
            }

            self::assertSame(401, (int) $this->connection()->fetchOne('SELECT MAX(status) FROM api_access_log WHERE api_token_id = ?', [$apiToken->getId()]));
            self::assertSame(200, $this->api('GET', '/api/ride', $token));
            self::assertSame(200, $this->api('GET', $this->with('/api/ride', $token), $token), 'die Kopfzeile gilt');
        }
    }

    public function testReadsCountPerTokenHoweverItIsSent(): void
    {
        [$apiToken, $token] = $this->queryToken([ApiScope::RideRead], [ApiScope::RideRead]);
        $container = static::getContainer();
        $address = $container->get('limiter.api_read')->create('127.0.0.1');
        $perToken = $container->get('limiter.api_read')->create('token-' . $apiToken->getId());
        $perToken->reset();
        $before = [$address->consume(0)->getRemainingTokens(), $perToken->consume(0)->getRemainingTokens()];

        $this->api('GET', '/api/ride', $token);
        $this->send($this->with('/api/ride', $token));

        self::assertSame([$before[0], $before[1] - 2], [$address->consume(0)->getRemainingTokens(), $perToken->consume(0)->getRemainingTokens()]);
        $perToken->reset();
    }

    public function testTooManyBadTokensFromOneAddressOnlyStopBadTokens(): void
    {
        [, $token] = $this->queryToken([ApiScope::RideRead], [ApiScope::RideRead]);

        for ($i = 0; $i < 30; ++$i) {
            self::assertSame(401, $this->send('/api/ride?token=' . (0 === $i % 2 ? 'cm_falsch' : '')));
        }

        self::assertSame(429, $this->send('/api/ride?token=cm_falsch'));
        $this->assertNotCached();
        self::assertSame(429, $this->api('GET', '/api/ride', 'cm_falsch'));

        self::assertSame(200, $this->send($this->with('/api/ride', $token)));
        self::assertSame(200, $this->api('GET', '/api/ride', $token));
    }

    public function testTheParameterIsNoFilterAndNotPartOfTheFreeQuery(): void
    {
        $this->boot(true);
        [, $token] = $this->queryToken([ApiScope::CityRead], [ApiScope::CityRead]);

        self::assertSame(200, $this->send($this->with(self::RIDES, $token)), 'die freie Abfrage geht mit jedem Token');
        self::assertSame(200, $this->send(str_replace('?', '?token=' . $token . '&', self::RIDES)));
        self::assertSame([], array_filter(array_keys($this->client->getRequest()->query->all()), static fn (string $name): bool => str_contains($name, 'token')));
    }

    public function testTheTokenAppearsInNoLogAndNoAnswer(): void
    {
        $log = static::getContainer()->getParameter('kernel.logs_dir') . '/test.log';

        foreach ([false, true] as $enforced) {
            $this->boot($enforced);
            [$apiToken, $token] = $this->queryToken([ApiScope::RideRead], [ApiScope::RideRead]);
            clearstatcache();
            $offset = is_file($log) ? (int) filesize($log) : 0;

            $paths = ['/api/ride', '/api/city', '/api/city/', '/api', '/api/', '/api/gibt-es-nicht', '/api/gibt/es/wirklich/nicht/hier', '/api/ride?size=abc', '/api/doc.json', '/%61pi/ride'];
            // Mit Host, sonst liest der Testclient //api als Hostnamen.
            array_push($paths, 'http://localhost//api', 'http://localhost//api/city', 'http://localhost//api/ride', 'http://localhost///api/city/', 'http://localhost/%2Fapi/city', '/API/city', '/API/city/', '/%5Capi/city/');

            foreach ($paths as $path) {
                foreach (['GET', 'HEAD', 'POST', 'DELETE'] as $method) {
                    $this->send($this->with($path, $token), method: $method);
                    self::assertStringNotContainsString($token, $this->answer(), $method . ' ' . $path);
                    $this->assertNotCached();
                }

                $this->send($path . (str_contains($path, '?') ? '&' : '?') . 'token[]=' . $token);
                self::assertStringNotContainsString($token, $this->answer(), $path);
            }

            $written = (string) file_get_contents($log, offset: $offset);
            self::assertStringContainsString('/api/ride', $written);
            self::assertStringNotContainsString($token, $written);

            $rows = $this->connection()->fetchAllAssociative('SELECT * FROM api_access_log WHERE api_token_id = ?', [$apiToken->getId()]);
            self::assertNotSame([], $rows);
            self::assertStringNotContainsString($token, (string) json_encode([$rows, $this->connection()->fetchAllAssociative('SELECT * FROM api_access_daily')]));
        }
    }

    public function testTheTokenIsRemovedFromTheReferer(): void
    {
        $token = ApiToken::PREFIX . str_repeat('a', 64);

        foreach (['/api/gibt/es/wirklich/nicht/hier', '/gibt/es/wirklich/nicht/hier'] as $path) {
            foreach (['token=' . $token => '', 'a=1&%74oken=' . $token => '?a=1', 'token[]=' . $token => ''] as $query => $rest) {
                $this->send($path, ['HTTP_REFERER' => 'http://localhost/api/ride?' . $query]);
                self::assertStringNotContainsString($token, $this->answer());
                self::assertSame('http://localhost/api/ride' . $rest, $this->client->getRequest()->headers->get('Referer'));
            }
        }

        $this->send('/login', ['HTTP_REFERER' => 'http://localhost/login?token=abc']);
        self::assertSame('http://localhost/login?token=abc', $this->client->getRequest()->headers->get('Referer'));
    }

    public function testRedirectsDropTheToken(): void
    {
        [, $token] = $this->queryToken([ApiScope::CityRead], [ApiScope::CityRead]);

        self::assertSame(301, $this->send($this->with('/api/city/?size=5', $token)));
        self::assertStringEndsWith('/api/city?size=5', (string) $this->client->getResponse()->headers->get('Location'));
        $this->assertNotCached();
    }

    public function testOtherAddressesKeepTheirParameter(): void
    {
        $this->send('/login?token=cm_abc');

        self::assertSame('cm_abc', $this->client->getRequest()->query->get('token'));
        self::assertNotSame('no-referrer', $this->client->getResponse()->headers->get('Referrer-Policy'));
    }

    public function testRequestsWithoutTheParameterKeepTheirHeaders(): void
    {
        self::assertSame(200, $this->send('/api/ride'));
        self::assertSame('strict-origin-when-cross-origin', $this->client->getResponse()->headers->get('Referrer-Policy'));
        self::assertStringNotContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
    }
}
