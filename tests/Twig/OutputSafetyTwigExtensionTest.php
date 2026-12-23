<?php declare(strict_types=1);

namespace Tests\Twig;

use App\Twig\Extension\OutputSafetyTwigExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;
use Twig\Environment;
use Twig\Loader\ArrayLoader as TwigArrayLoader;

final class OutputSafetyTwigExtensionTest extends TestCase
{
    private const string PAYLOAD = '<img src=x onerror=alert(1)>';

    private function twig(string $template): Environment
    {
        $translator = new Translator('de');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', ['hint.text' => '<p>Tour in %city% am %dateTime%.</p>'], 'de');

        $twig = new Environment(new TwigArrayLoader(['t' => $template]), ['autoescape' => 'html']);
        $twig->addExtension(new OutputSafetyTwigExtension($translator));

        return $twig;
    }

    public function testHintTransEscapesParametersButKeepsTheTranslationMarkup(): void
    {
        $html = $this->twig("{{ 'hint.text'|hint_trans({'%city%': city, '%dateTime%': '01.01.2027'})|raw }}")
            ->render('t', ['city' => self::PAYLOAD]);

        self::assertSame('<p>Tour in &lt;img src=x onerror=alert(1)&gt; am 01.01.2027.</p>', $html);
    }

    public function testHintTransInADataAttributeDecodesToEscapedHtml(): void
    {
        // So steht es in den Templates: data-modal-hint-text="{{ …|hint_trans(…) }}".
        // dataset liefert den Attributwert dekodiert -- und der Dialog gibt ihn als
        // HTML aus. Dekodiert darf darin kein <img stehen.
        $html = $this->twig("<a data-modal-hint-text=\"{{ 'hint.text'|hint_trans({'%city%': city}) }}\"></a>")
            ->render('t', ['city' => '"><img src=x onerror=alert(1)>']);

        preg_match('/data-modal-hint-text="([^"]*)"/', $html, $match);
        $decoded = html_entity_decode($match[1], \ENT_QUOTES | \ENT_HTML5, 'UTF-8');

        self::assertStringNotContainsString('<img', $decoded);
        self::assertStringContainsString('&lt;img', $decoded);
        self::assertStringStartsWith('<p>', $decoded);
    }

    public function testSafeUrlFilterDropsScriptUrls(): void
    {
        $twig = $this->twig('<a href="{{ url|safe_url }}">x</a>');

        self::assertSame('<a href="">x</a>', $twig->render('t', ['url' => 'javascript:alert(1)']));
        self::assertSame('<a href="https://example.org/?a=1&amp;b=2">x</a>', $twig->render('t', ['url' => 'https://example.org/?a=1&b=2']));
    }

    public function testSafeUrlFilterAllowsRelativeOnRequest(): void
    {
        $twig = $this->twig('{{ url|safe_url(true) }}|{{ url|safe_url }}');

        self::assertSame('/hamburg|', $twig->render('t', ['url' => '/hamburg']));
    }

    public function testSafeUrlFilterAllowsContactLinksOnRequest(): void
    {
        $twig = $this->twig('{{ url|safe_url(true, true) }}|{{ url|safe_url(true) }}');

        self::assertSame('mailto:info@criticalmass.in|', $twig->render('t', ['url' => 'mailto:info@criticalmass.in']));
        self::assertSame('hamburg|hamburg', $twig->render('t', ['url' => 'hamburg']));
        self::assertSame('|', $twig->render('t', ['url' => 'javascript:alert(1)']));
    }
}
