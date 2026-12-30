<?php declare(strict_types=1);

namespace Tests\Criticalmass\Embed;

use App\Criticalmass\Embed\MarkdownText;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class MarkdownTextTest extends TestCase
{
    #[TestWith(['Critical Mass Köln', 'Critical Mass Köln'])]
    #[TestWith(["Köln\n\n# Titel", 'Köln # Titel'])]
    #[TestWith(['a](b) [c]', 'a\](b) \[c\]'])]
    #[TestWith(['a\\', 'a\\\\'])]
    #[TestWith(['<b>&`x`', '&lt;b&gt;&amp;\`x\`'])]
    public function testEscapes(string $text, string $expected): void
    {
        self::assertSame($expected, MarkdownText::escape($text));
    }
}
