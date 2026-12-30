<?php declare(strict_types=1);

namespace Tests\Criticalmass\TextParser;

use App\Criticalmass\TextParser\CriticalParser;
use App\Criticalmass\TextParser\TextCache\TextCacheInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class CriticalParserTest extends TestCase
{
    /** @var array<string, string> */
    private array $cache = [];

    private function parser(): CriticalParser
    {
        $textCache = new class($this->cache) implements TextCacheInterface {
            /** @param array<string, string> $store */
            public function __construct(private array &$store)
            {
            }

            public function has(string $rawText): bool
            {
                return array_key_exists($rawText, $this->store);
            }

            public function get(string $rawText): string
            {
                return $this->store[$rawText];
            }

            public function set(string $rawText, string $parsedText): TextCacheInterface
            {
                $this->store[$rawText] = $parsedText;

                return $this;
            }
        };

        return new CriticalParser($textCache);
    }

    #[Test]
    public function convertsMarkdownToHtml(): void
    {
        self::assertSame("<p><strong>bold</strong> and <em>italic</em></p>\n", $this->parser()->parse('**bold** and *italic*'));
    }

    #[Test]
    public function rawHtmlIsStripped(): void
    {
        $html = $this->parser()->parse('hello <script>alert(1)</script> world');

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('hello', $html);
        self::assertStringContainsString('world', $html);
    }

    #[Test]
    public function unsafeLinksLoseTheirHref(): void
    {
        $html = $this->parser()->parse('[click](javascript:alert(1))');

        self::assertStringNotContainsString('javascript:', $html);
        self::assertStringContainsString('<a>click</a>', $html);
    }

    #[Test]
    public function explicitLinksAreKept(): void
    {
        self::assertSame(
            "<p><a href=\"https://criticalmass.in/\">CM</a></p>\n",
            $this->parser()->parse('[CM](https://criticalmass.in/)')
        );
    }

    #[Test]
    public function parsedTextIsCached(): void
    {
        $parser = $this->parser();

        $parser->parse('# Title');

        self::assertSame(["# Title" => "<h1>Title</h1>\n"], $this->cache);
    }

    #[Test]
    public function cachedTextIsReturnedWithoutReparsing(): void
    {
        $this->cache['# Title'] = '<p>from cache</p>';

        self::assertSame('<p>from cache</p>', $this->parser()->parse('# Title'));
    }

    #[Test]
    public function bareUrlsAreAutolinked(): void
    {
        $html = $this->parser()->parse('see https://criticalmass.in/hamburg now');

        self::assertSame("<p>see <a href=\"https://criticalmass.in/hamburg\">https://criticalmass.in/hamburg</a> now</p>\n", $html);
    }

    /** @return iterable<string, array{string}> */
    public static function ownImages(): iterable
    {
        yield 'main host' => ['https://criticalmass.in/photos/a.jpg'];
        yield 'main host in upper case' => ['HTTPS://CriticalMass.in/photos/a.jpg'];
        yield 'subdomain' => ['https://www.criticalmass.one/photos/a.jpg'];
        yield 'path' => ['/photos/a.jpg'];
        yield 'with query' => ['/photos/a.JPEG?v=2'];
        yield 'embedded image' => ['data:image/png;base64,AAAA'];
    }

    #[Test]
    #[DataProvider('ownImages')]
    public function ownImagesStayImages(string $url): void
    {
        self::assertSame(
            sprintf("<p><img src=\"%s\" alt=\"Foto\" /></p>\n", $url),
            $this->parser()->parse(sprintf('![Foto](%s)', $url))
        );
    }

    #[Test]
    #[TestWith(['https://criticalmass.in/login'])]
    #[TestWith(['/hamburg/2026-12-25'])]
    #[TestWith(['/login?next=a.jpg'])]
    public function ownPagesAreNoImages(string $url): void
    {
        self::assertSame(
            sprintf("<p><a href=\"%s\">Foto</a></p>\n", $url),
            $this->parser()->parse(sprintf('![Foto](%s)', $url))
        );
    }

    /** @return iterable<string, array{string}> */
    public static function foreignImages(): iterable
    {
        yield 'other host' => ['https://example.com/a.jpg'];
        yield 'own name as prefix' => ['https://criticalmass.in.example.com/a.jpg'];
        yield 'own name as suffix' => ['https://notcriticalmass.in/a.jpg'];
        yield 'own name as user info' => ['https://criticalmass.in@example.com/a.jpg'];
        yield 'scheme-relative' => ['//example.com/a.jpg'];
    }

    #[Test]
    #[DataProvider('foreignImages')]
    public function foreignImagesBecomeLinks(string $url): void
    {
        self::assertSame(
            sprintf("<p><a rel=\"nofollow noopener\" href=\"%s\">Foto</a></p>\n", $url),
            $this->parser()->parse(sprintf('![Foto](%s)', $url))
        );
    }

    #[Test]
    public function foreignImageWithoutDescriptionShowsItsAddress(): void
    {
        self::assertSame(
            "<p><a rel=\"nofollow noopener\" href=\"https://example.com/a.jpg\">https://example.com/a.jpg</a></p>\n",
            $this->parser()->parse('![](https://example.com/a.jpg)')
        );
    }

    #[Test]
    public function foreignImageInsideALinkKeepsTheOuterLink(): void
    {
        self::assertSame(
            "<p><a href=\"https://criticalmass.in/hamburg\">Foto</a></p>\n",
            $this->parser()->parse('[![Foto](https://example.com/a.jpg)](https://criticalmass.in/hamburg)')
        );
    }

    #[Test]
    public function foreignImageDefinedByReferenceBecomesALink(): void
    {
        self::assertStringNotContainsString('<img', $this->parser()->parse("![Foto][1]\n\n[1]: https://example.com/a.jpg"));
    }

    #[Test]
    public function externalLinksCarryRelAttributes(): void
    {
        self::assertSame(
            "<p><a rel=\"nofollow noopener\" href=\"https://example.com/\">Seite</a></p>\n",
            $this->parser()->parse('[Seite](https://example.com/)')
        );
    }

    #[Test]
    public function nestingIsLimited(): void
    {
        $html = $this->parser()->parse(str_repeat('> ', 200) . 'Zitat');

        self::assertLessThanOrEqual(20, substr_count($html, '<blockquote>'));
        self::assertStringContainsString('Zitat', $html);
    }

    #[Test]
    public function usualQuoteDepthIsKept(): void
    {
        self::assertSame(5, substr_count($this->parser()->parse('> > > > > Zitat'), '<blockquote>'));
    }

    #[Test]
    public function delimitersPerLineAreLimited(): void
    {
        $html = $this->parser()->parse(str_repeat('*a* ', 2000));

        self::assertLessThanOrEqual(500, substr_count($html, '<em>'));
        self::assertGreaterThan(0, substr_count($html, '<em>'));
    }

    #[Test]
    public function textsAboveTheWritingLimitAreStillRendered(): void
    {
        $text = str_repeat('Wort ', 20_000);

        self::assertSame('<p>' . trim($text) . "</p>\n", $this->parser()->parse($text));
    }
}
