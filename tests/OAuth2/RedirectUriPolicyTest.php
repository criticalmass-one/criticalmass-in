<?php declare(strict_types=1);

namespace Tests\OAuth2;

use App\OAuth2\RedirectUriPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Die Regel für redirect_uris gilt bei der Registrierung und beim
 * Autorisieren; der angezeigte Host muss der sein, den der Browser ansteuert.
 */
final class RedirectUriPolicyTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function allowed(): iterable
    {
        yield 'https' => ['https://claude.ai/api/mcp/auth_callback'];
        yield 'https mit Port und Query' => ['https://connector.example.org:8443/cb?x=a@b'];
        yield 'Loopback' => ['http://127.0.0.1:33418/callback'];
        yield 'localhost' => ['http://localhost/callback'];
        yield 'IPv6-Loopback' => ['http://[::1]:8080/cb'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refused(): iterable
    {
        yield 'Backslash vor Zugangsdaten' => ['https://evil.example\@claude.ai/cb'];
        yield 'kodierter Backslash' => ['https://evil.example%5C@claude.ai/cb'];
        yield 'Zugangsdaten' => ['https://claude.ai@evil.example/cb'];
        yield 'Semikolon in Zugangsdaten' => ['https://evil.example;@claude.ai/'];
        yield 'Fragment' => ['https://claude.ai/cb#x'];
        yield 'http fremd' => ['http://claude.ai/cb'];
        yield 'eigenes Schema' => ['claude://callback'];
        yield 'javascript' => ['javascript:alert(1)'];
        yield 'Leerzeichen' => ['https://claude.ai /cb'];
        yield 'Prozent im Host' => ['https://evil%2eexample/cb'];
    }

    #[DataProvider('allowed')]
    public function testAllowed(string $uri): void
    {
        self::assertNull(RedirectUriPolicy::problem($uri));
    }

    #[DataProvider('refused')]
    public function testRefused(string $uri): void
    {
        self::assertNotNull(RedirectUriPolicy::problem($uri));
    }

    public function testDisplayHostShowsHostAndPort(): void
    {
        self::assertSame('claude.ai', RedirectUriPolicy::displayHost('https://Claude.AI/cb'));
        self::assertSame('127.0.0.1:33418', RedirectUriPolicy::displayHost('http://127.0.0.1:33418/cb'));
    }

    /**
     * Für eine unzulässige Adresse (etwa von einem Altclient) nie den
     * vorgetäuschten Host, sondern die ganze Adresse.
     */
    public function testDisplayHostNeverShowsASpoofedHost(): void
    {
        $uri = 'https://evil.example\@claude.ai/cb';

        self::assertSame($uri, RedirectUriPolicy::displayHost($uri));
        self::assertSame('claude.ai', parse_url($uri, PHP_URL_HOST), 'So las PHP die Adresse vorher.');
    }
}
