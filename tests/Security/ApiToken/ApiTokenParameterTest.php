<?php declare(strict_types=1);

namespace Tests\Security\ApiToken;

use App\Security\ApiToken\ApiTokenParameter;
use App\Security\ApiToken\ApiTokenRequestMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class ApiTokenParameterTest extends TestCase
{
    /** @param array<string, string> $server */
    private function request(string $query, string $method = 'GET', array $server = []): Request
    {
        // Zu tief Geschachteltes verwirft PHP mit einer Warnung, wie bei einer echten Anfrage.
        @parse_str($query, $parameters);
        $uri = '/api/ride' . ('' === $query ? '' : '?' . $query);

        $request = new Request($parameters, server: $server + [
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => $uri,
            'QUERY_STRING' => $query,
            'REDIRECT_QUERY_STRING' => $query,
            'HTTP_HOST' => 'localhost',
            'argv' => [$query],
            'argc' => 1,
        ]);
        // Die Adresse ist schon einmal gelesen und damit gemerkt.
        $request->getUri();
        ApiTokenParameter::extractFrom($request);

        return $request;
    }

    /** @return iterable<string, array{string, string|null, string}> Abfrage, Token, Rest */
    public static function queries(): iterable
    {
        yield 'allein' => ['token=cm_abc', 'cm_abc', ''];
        yield 'am Anfang' => ['token=cm_abc&size=5', 'cm_abc', 'size=5'];
        yield 'in der Mitte' => ['a=1&token=cm_abc&b=%20x', 'cm_abc', 'a=1&b=%20x'];
        yield 'am Ende' => ['a=1&a=2&token=cm_abc', 'cm_abc', 'a=1&a=2'];
        yield 'kodierter Name' => ['%74oken=cm_abc', 'cm_abc', ''];
        yield 'Leerzeichen davor' => ['+token=cm_abc&a=1', 'cm_abc', 'a=1'];
        yield 'Nullbyte im Namen' => ['token%00x=cm_abc', 'cm_abc', ''];
        yield 'kein Parameter' => ['a=1', null, 'a=1'];
        yield 'aehnliche Namen' => ['tokens=1&mytoken=2', null, 'tokens=1&mytoken=2'];
        yield 'leer' => ['token=&a=1', '', 'a=1'];
        yield 'ohne Wert' => ['token', '', ''];
        yield 'ohne Vorsatz' => ['token=test-service-token', '', ''];
        yield 'doppelt' => ['token=cm_abc&token=cm_abc', '', ''];
        yield 'doppelt, einmal kodiert' => ['token=cm_abc&a=1&%74oken=cm_def', '', 'a=1'];
        yield 'Liste' => ['token[]=cm_abc', '', ''];
        yield 'kodierte Liste' => ['token%5Bx%5D=cm_abc&a=1', '', 'a=1'];
        yield 'offene Klammer' => ['token[=cm_abc', '', ''];
        yield 'tief geschachtelt' => ['token' . str_repeat('[a]', 80) . '=cm_abc', '', ''];
    }

    #[DataProvider('queries')]
    public function testTheParameterLeavesTheRequest(string $query, ?string $token, string $rest): void
    {
        foreach (['GET', 'HEAD'] as $method) {
            $request = $this->request($query, $method);
            parse_str($rest, $parameters);

            self::assertSame($token, ApiTokenRequestMatcher::extract($request));
            self::assertSame(null !== $token, ApiTokenParameter::wasSent($request));
            self::assertSame($parameters, $request->query->all());
            self::assertSame($rest, $request->server->get('QUERY_STRING'));
            self::assertSame($rest, $request->server->get('REDIRECT_QUERY_STRING'));
            self::assertSame('/api/ride' . ('' === $rest ? '' : '?' . $rest), $request->getRequestUri());
            self::assertSame('/api/ride', $request->getPathInfo());

            if (null !== $token) {
                self::assertStringNotContainsString('cm_abc', $request->getUri() . json_encode($request->server->all()));
            }
        }
    }

    public function testTheHeaderWins(): void
    {
        foreach (['cm_abc', '', 'cm_abc&token=cm_def'] as $value) {
            $request = $this->request('token=' . $value, server: ['HTTP_AUTHORIZATION' => 'Bearer cm_header']);

            self::assertSame('cm_header', ApiTokenRequestMatcher::extract($request));
            self::assertSame([], $request->query->all());
        }
    }

    /** Ein fremder Anmeldekopf traegt kein API-Token; der Parameter gilt weiter. */
    public function testOtherAuthorizationHeadersDoNotHideTheParameter(): void
    {
        $request = $this->request('token=cm_abc', server: ['HTTP_AUTHORIZATION' => 'Basic eDp5']);

        self::assertSame('cm_abc', ApiTokenRequestMatcher::extract($request));
    }

    /** @return iterable<string, array{string, array<string, string>}> */
    public static function writes(): iterable
    {
        foreach (['POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'] as $method) {
            yield $method => [$method, []];
        }

        foreach (['GET', 'HEAD', 'PUT', 'OPTIONS'] as $override) {
            yield 'POST als ' . $override => ['POST', ['HTTP_X_HTTP_METHOD_OVERRIDE' => $override]];
        }
    }

    /** @param array<string, string> $server */
    #[DataProvider('writes')]
    public function testOnlyReadsUseTheParameter(string $method, array $server): void
    {
        $request = $this->request('token=cm_abc&_method=GET', $method, $server);

        self::assertNull(ApiTokenRequestMatcher::extract($request));
        self::assertTrue(ApiTokenParameter::wasSent($request));
        self::assertSame('/api/ride?_method=GET', $request->getRequestUri());
    }

    public function testTheBodyStays(): void
    {
        $request = Request::create('/api/ride?token=cm_abc', 'POST', ['a' => '1'], ['c' => '2'], [], ['HTTP_X_TEST' => 'x'], '{"b":1}');
        ApiTokenParameter::extractFrom($request);

        self::assertSame('{"b":1}', $request->getContent());
        self::assertSame('1', $request->request->get('a'));
        self::assertSame('2', $request->cookies->get('c'));
        self::assertSame('x', $request->headers->get('X-Test'));
    }
}
