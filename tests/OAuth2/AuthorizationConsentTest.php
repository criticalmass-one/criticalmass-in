<?php declare(strict_types=1);

namespace Tests\OAuth2;

use App\OAuth2\AuthorizationConsent;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class AuthorizationConsentTest extends TestCase
{
    private const string VERIFIER = 'verifier-0123456789-0123456789-0123456789-0123';

    public function testReturnsExactlyTheGrantedScopesOnce(): void
    {
        $consent = new AuthorizationConsent('secret', new ArrayAdapter());
        $challenge = rtrim(strtr(base64_encode(hash('sha256', self::VERIFIER, true)), '+/', '-_'), '=');

        $consent->grantWriteScopes('app', 'user', $challenge, 'S256', ['city:write']);

        self::assertSame([], $consent->consumeWriteGrant('app', 'other', self::VERIFIER));
        self::assertSame([], $consent->consumeWriteGrant('app', 'user', 'another-verifier'));
        self::assertSame(['city:write'], $consent->consumeWriteGrant('app', 'user', self::VERIFIER));
        self::assertSame([], $consent->consumeWriteGrant('app', 'user', self::VERIFIER));
    }
}
