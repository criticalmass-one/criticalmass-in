<?php declare(strict_types=1);

namespace App\Criticalmass\TextParser;

/**
 * Laengengrenzen fuer Texte aus Nutzerhand, in Zeichen. Geprueft wird nur beim
 * Schreiben; laengere Texte aus der Zeit davor werden weiter angezeigt.
 */
final class TextLength
{
    /** Kommentare, Statusbeitraege und Forenbeitraege. */
    public const int POST = 10_000;

    /** Beschreibungen von Staedten, Touren, Mini-Masses und Fotos. */
    public const int DESCRIPTION = 50_000;

    public const string MESSAGE_TOO_LONG = 'Der Text ist zu lang, höchstens {{ limit }} Zeichen sind möglich.';

    /**
     * Formulare schicken Zeilenumbrueche als CRLF, maxlength und die Vorschau
     * zaehlen sie als ein Zeichen. Nur zum Zaehlen, der Text bleibt, wie er ist.
     */
    public static function normalizeLineBreaks(string $text): string
    {
        return str_replace("\r\n", "\n", $text);
    }
}
