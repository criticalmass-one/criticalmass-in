<?php declare(strict_types=1);

namespace Tests\Criticalmass\Util;

use App\Criticalmass\Util\SafeUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SafeUrlTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function unsafeUrls(): iterable
    {
        yield 'javascript' => ['javascript:alert(document.cookie)'];
        yield 'javascript gross' => ['JavaScript:alert(1)'];
        yield 'javascript mit Leerraum davor' => ["  javascript:alert(1)"];
        yield 'javascript mit Tab im Schema' => ["java\tscript:alert(1)"];
        yield 'javascript mit Zeilenumbruch' => ["java\nscript:alert(1)"];
        yield 'data' => ['data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg=='];
        yield 'vbscript' => ['vbscript:msgbox(1)'];
        yield 'file' => ['file:///etc/passwd'];
        yield 'ohne Host' => ['http://'];
        yield 'nur Schema-Rest' => ['https:/evil.tld'];
        yield 'protokollrelativ' => ['//evil.tld/x'];
        yield 'relativ' => ['/pfad'];
        yield 'Attributausbruch' => ['" onmouseover="alert(1)'];
        yield 'leer' => [''];
    }

    #[DataProvider('unsafeUrls')]
    public function testUnsafeUrlsAreRejected(string $url): void
    {
        self::assertNull(SafeUrl::sanitize($url));
        self::assertFalse(SafeUrl::isSafe($url));
    }

    public function testNullStaysNull(): void
    {
        self::assertNull(SafeUrl::sanitize(null));
    }

    /** @return iterable<string, array{string}> */
    public static function safeUrls(): iterable
    {
        yield 'https' => ['https://criticalmass.in/hamburg'];
        yield 'http' => ['http://example.org/feed?x=1&y=2#a'];
        yield 'Grossschreibung' => ['HTTPS://Example.org/'];
        yield 'Mastodon' => ['https://norden.social/@cm/112233'];
    }

    #[DataProvider('safeUrls')]
    public function testHttpUrlsPass(string $url): void
    {
        self::assertSame($url, SafeUrl::sanitize($url));
    }

    public function testSurroundingWhitespaceIsTrimmed(): void
    {
        self::assertSame('https://example.org/', SafeUrl::sanitize("  https://example.org/ \n"));
    }

    public function testRelativeOnlyWhenAllowed(): void
    {
        self::assertSame('/hamburg', SafeUrl::sanitize('/hamburg', true));
        self::assertSame('#oben', SafeUrl::sanitize('#oben', true));
        self::assertSame('?page=2', SafeUrl::sanitize('?page=2', true));
        self::assertNull(SafeUrl::sanitize('//evil.tld', true));
        self::assertNull(SafeUrl::sanitize('/\\evil.tld', true));
        self::assertNull(SafeUrl::sanitize('javascript:alert(1)', true));
        self::assertNull(SafeUrl::sanitize('hamburg'));
    }

    /** @return iterable<string, array{string}> */
    public static function relativePathsWithoutScheme(): iterable
    {
        yield 'Stadtslug' => ['hamburg'];
        yield 'Unterpfad' => ['hamburg/2026-12-25'];
        yield 'Punkt' => ['./kalender'];
        yield 'Eltern' => ['../calendar?x=1'];
        yield 'Abfrage' => ['hamburg?a=b:c'];
    }

    #[DataProvider('relativePathsWithoutScheme')]
    public function testRelativePathsWithoutSchemeOnlyWhenRelativeIsAllowed(string $url): void
    {
        self::assertSame($url, SafeUrl::sanitize($url, true));
        self::assertNull(SafeUrl::sanitize($url));
    }

    /** @return iterable<string, array{string}> */
    public static function unsafeEvenWhenRelativeAndContactAreAllowed(): iterable
    {
        yield 'javascript' => ['javascript:alert(1)'];
        yield 'javascript mit Leerzeichen' => ['java script:alert(1)'];
        yield 'data' => ['data:text/html,x'];
        yield 'protokollrelativ' => ['//evil.tld'];
        yield 'Backslash vorn' => ['\\\\evil.tld'];
        yield 'Slash Backslash' => ['/\\evil.tld'];
        yield 'Tab im Schema' => ["java\tscript:alert(1)"];
        yield 'mailto mit Slashes' => ['mailto://evil.tld'];
    }

    #[DataProvider('unsafeEvenWhenRelativeAndContactAreAllowed')]
    public function testDangerousUrlsStayRejectedInTheMostPermissiveMode(string $url): void
    {
        self::assertNull(SafeUrl::sanitize($url, true, true));
    }

    public function testContactUrlsOnlyWhenAllowed(): void
    {
        self::assertSame('mailto:info@criticalmass.in', SafeUrl::sanitize('mailto:info@criticalmass.in', false, true));
        self::assertSame('tel:+4940123', SafeUrl::sanitize('tel:+4940123', true, true));
        self::assertNull(SafeUrl::sanitize('mailto:info@criticalmass.in', true));
        self::assertNull(SafeUrl::sanitize('mailto:info@criticalmass.in'));
    }
}
