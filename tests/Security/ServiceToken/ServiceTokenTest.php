<?php declare(strict_types=1);

namespace Tests\Security\ServiceToken;

use App\Security\ServiceToken\ServiceToken;
use App\Security\ServiceToken\ServiceTokenAuthenticator;
use App\Security\ServiceToken\ServiceTokenRequestMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;

final class ServiceTokenTest extends TestCase
{
    private function request(string $method, string $path, ?string $token): Request
    {
        $request = Request::create($path, $method);

        if (null !== $token) {
            $request->headers->set(ServiceToken::HEADER, $token);
        }

        return $request;
    }

    public function testValidTokenMatches(): void
    {
        self::assertTrue((new ServiceToken('s3cret'))->istGueltig($this->request('POST', '/api/x', 's3cret')));
    }

    public function testWrongTokenDoesNotMatch(): void
    {
        self::assertFalse((new ServiceToken('s3cret'))->istGueltig($this->request('POST', '/api/x', 'falsch')));
    }

    public function testMissingHeaderDoesNotMatch(): void
    {
        self::assertFalse((new ServiceToken('s3cret'))->istGueltig($this->request('POST', '/api/x', null)));
    }

    public function testEmptyConfiguredTokenNeverMatches(): void
    {
        self::assertFalse((new ServiceToken(''))->istGueltig($this->request('POST', '/api/x', '')));
        self::assertFalse((new ServiceToken(''))->istGueltig($this->request('POST', '/api/x', 'irgendwas')));
    }

    /** @return iterable<string, array{string, string, ?string, bool}> */
    public static function matcherCases(): iterable
    {
        yield 'POST mit Token' => ['POST', '/api/city/hamburg/activity', 'x', true];
        yield 'PUT mit Token' => ['PUT', '/api/hamburg/2026-12-25/weather', 'x', true];
        yield 'DELETE mit Token' => ['DELETE', '/api/weather/1', 'x', true];
        yield 'PATCH mit Token' => ['PATCH', '/api/weather/1', 'x', true];
        yield 'POST ohne Token' => ['POST', '/api/city/hamburg/activity', null, false];
        yield 'GET mit Token' => ['GET', '/api/city', 'x', false];
        yield 'POST ausserhalb /api' => ['POST', '/login_check', 'x', false];
        yield 'POST auf /apix' => ['POST', '/apix', 'x', false];
    }

    #[DataProvider('matcherCases')]
    public function testRequestMatcher(string $method, string $path, ?string $token, bool $expected): void
    {
        self::assertSame($expected, (new ServiceTokenRequestMatcher())->matches($this->request($method, $path, $token)));
    }

    public function testAuthenticatorGrantsServiceRole(): void
    {
        $authenticator = new ServiceTokenAuthenticator(new ServiceToken('s3cret'));
        $passport = $authenticator->authenticate($this->request('POST', '/api/x', 's3cret'));

        self::assertSame([ServiceTokenAuthenticator::ROLE], $passport->getUser()->getRoles());
        self::assertSame(ServiceTokenAuthenticator::IDENTIFIER, $passport->getUser()->getUserIdentifier());
    }

    public function testAuthenticatorRejectsWrongToken(): void
    {
        $this->expectException(BadCredentialsException::class);

        (new ServiceTokenAuthenticator(new ServiceToken('s3cret')))->authenticate($this->request('POST', '/api/x', 'falsch'));
    }

    public function testAuthenticatorFailureIs401(): void
    {
        $response = (new ServiceTokenAuthenticator(new ServiceToken('s3cret')))
            ->onAuthenticationFailure($this->request('POST', '/api/x', 'falsch'), new AuthenticationException());

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response?->getStatusCode());
    }
}
