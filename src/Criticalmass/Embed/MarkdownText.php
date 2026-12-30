<?php declare(strict_types=1);

namespace App\Criticalmass\Embed;

/**
 * Text fuer ein Markdown-Schnipsel, das roh auf fremden Seiten landet: eine Zeile,
 * ohne HTML und ohne Zeichen, die ein Bild- oder Link-Element beenden.
 */
final class MarkdownText
{
    private function __construct()
    {
    }

    public static function escape(string $text): string
    {
        $text = trim((string) preg_replace('/[\p{Cc}\s\x{2028}\x{2029}]+/u', ' ', mb_scrub($text, 'UTF-8')));
        $text = addcslashes($text, '\\[]`*_');

        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);
    }
}
