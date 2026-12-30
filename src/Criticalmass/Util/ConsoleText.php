<?php declare(strict_types=1);

namespace App\Criticalmass\Util;

use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Gespeicherte Texte (Namen, Titel, Orte, Dateinamen, Fehlermeldungen) fuer die
 * Konsole. Jeder Befehl gibt sie nur hierueber aus; ConsoleTextUsageTest prueft das.
 */
final class ConsoleText
{
    private function __construct()
    {
    }

    /**
     * Einzeilig und ohne Steuer- und Formatzeichen. Fuer die Bloecke von SymfonyStyle
     * (success, error, warning, note, info), die Auszeichnungen selbst maskieren.
     */
    public static function plain(?string $text): string
    {
        $text = mb_scrub((string) $text, 'UTF-8');

        return (string) preg_replace(['/\p{Cc}+/u', '/[\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u'], [' ', ''], $text);
    }

    /**
     * Dasselbe, dazu mit maskierten Auszeichnungen (<info>, <fg=red>). Fuer writeln(),
     * listing(), Tabellen und Rueckfragen.
     */
    public static function escaped(?string $text): string
    {
        return OutputFormatter::escape(self::plain($text));
    }
}
