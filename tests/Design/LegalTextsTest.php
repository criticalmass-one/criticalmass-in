<?php declare(strict_types=1);

namespace Tests\Design;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Impressum und Datenschutzerklärung stehen je Ansicht in einem eigenen Template.
 * Wer eine Fassung ändert und die andere vergisst, scheitert hier.
 */
final class LegalTextsTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function legalTemplates(): iterable
    {
        yield 'impress' => ['Static/impress.html.twig'];
        yield 'privacy' => ['Static/privacy.html.twig'];
    }

    #[DataProvider('legalTemplates')]
    public function testBothDesignsShowTheSameText(string $template): void
    {
        $old = $this->paragraphs($template);

        self::assertGreaterThan(20, count($old));
        self::assertSame($old, $this->paragraphs('v2/' . $template));
    }

    #[DataProvider('legalTemplates')]
    public function testBothDesignsLinkToTheSameTargets(string $template): void
    {
        self::assertSame($this->attributes($template), $this->attributes('v2/' . $template));
    }

    /** @return list<string> */
    private function paragraphs(string $template): array
    {
        $html = (string) preg_replace('/\{%.*?%\}|\{\{ (?:block|breadcrumb).*?\}\}|\{#.*?#\}/s', '', $this->source($template));
        $texts = [];

        foreach (preg_split('#</?(?:p|li|ul|h\d|div|section|article|nav|header|summary|details)\b[^>]*>#', $html) ?: [] as $part) {
            $text = trim((string) preg_replace('/\s+/u', ' ', strip_tags($part)));

            if ('' !== $text) {
                $texts[$text] = true;
            }
        }

        $texts = array_keys($texts);
        sort($texts);

        return $texts;
    }

    /** @return list<string> */
    private function attributes(string $template): array
    {
        preg_match_all('/\b(?:href|src|id)="([^"]+)"/', $this->source($template), $matches);

        $values = array_values(array_unique($matches[1]));
        sort($values);

        return $values;
    }

    private function source(string $template): string
    {
        return (string) file_get_contents(\dirname(__DIR__, 2) . '/templates/' . $template);
    }
}
