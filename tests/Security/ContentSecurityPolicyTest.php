<?php declare(strict_types=1);

namespace Tests\Security;

use App\Security\ContentSecurityPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

final class ContentSecurityPolicyTest extends TestCase
{
    /**
     * @return array<string, list<string>>
     */
    private function directives(ContentSecurityPolicy $policy): array
    {
        $directives = [];

        foreach (explode('; ', $policy->headerValue()) as $directive) {
            $sources = explode(' ', $directive);
            $directives[array_shift($sources)] = $sources;
        }

        return $directives;
    }

    public function testTheSwitchOnlyChangesTheHeaderName(): void
    {
        $reporting = new ContentSecurityPolicy(false, 'https://captcha.example', 'https://maps.jetzt');
        $enforcing = new ContentSecurityPolicy(true, 'https://captcha.example', 'https://maps.jetzt');

        self::assertSame('Content-Security-Policy-Report-Only', $reporting->headerName());
        self::assertSame('Content-Security-Policy', $enforcing->headerName());
        self::assertSame($reporting->headerValue(), $enforcing->headerValue());
    }

    public function testScriptsComeFromTheOwnHostOnly(): void
    {
        $directives = $this->directives(new ContentSecurityPolicy(true, 'https://captcha.example', 'https://maps.jetzt'));

        self::assertSame(["'self'"], $directives['script-src']);
        self::assertSame(["'self'", 'blob:'], $directives['worker-src']);
        self::assertSame(['/csp-report'], $directives['report-uri']);
    }

    public function testConnectionsAndImagesAreLimitedToTheServicesInUse(): void
    {
        $directives = $this->directives(new ContentSecurityPolicy(true, 'https://captcha.example:8443/path/', 'http://localhost:8010'));

        self::assertSame(
            ["'self'", 'https://maps.jetzt', 'https://matomo.caldera.cc', 'https://captcha.example:8443'],
            $directives['connect-src'],
        );
        self::assertContains('http://localhost:8010', $directives['img-src']);
        self::assertNotContains('https:', $directives['img-src']);
    }

    public function testAnUnusableServiceAddressIsLeftOut(): void
    {
        $policy = new ContentSecurityPolicy(true, "https://captcha.example; script-src *", '');

        self::assertStringNotContainsString('captcha.example', $policy->headerValue());
        self::assertStringNotContainsString('script-src *', $policy->headerValue());
        self::assertStringNotContainsString('  ', $policy->headerValue());
    }

    /** @return iterable<string, array{string}> */
    public static function templates(): iterable
    {
        foreach ((new Finder())->files()->in(\dirname(__DIR__, 2) . '/templates')->name('*.html.twig')->exclude('email') as $file) {
            yield $file->getRelativePathname() => [$file->getContents()];
        }
    }

    /**
     * Inline-Skripte, Handler in Attributen und Skripte anderer Hosts blockiert die
     * Richtlinie. Stattdessen einen Stimulus-Controller nehmen.
     */
    #[DataProvider('templates')]
    public function testTemplatesWorkUnderThePolicy(string $template): void
    {
        $template = (string) preg_replace('/\{#.*?#\}/s', '', $template);

        self::assertDoesNotMatchRegularExpression('/<script(?![^>]*\ssrc=)[^>]*>/i', $template);
        self::assertDoesNotMatchRegularExpression('/<script[^>]*\ssrc="(?!\{\{ asset\()/i', $template);
        self::assertDoesNotMatchRegularExpression('/\son[a-z]{3,}\s*=\s*["\']/i', $template);
        self::assertDoesNotMatchRegularExpression('/["\']\s*javascript:/i', $template);
    }

    public function testScriptsDoNotCompileCodeInTheBrowser(): void
    {
        foreach ((new Finder())->files()->in(\dirname(__DIR__, 2) . '/assets')->name('*.js') as $file) {
            self::assertDoesNotMatchRegularExpression(
                '/(?:from|import\()\s*[\'"]handlebars|\beval\(|new Function\(/',
                (string) preg_replace('~^\s*(?://|\*).*$~m', '', $file->getContents()),
                $file->getRelativePathname(),
            );
        }
    }
}
