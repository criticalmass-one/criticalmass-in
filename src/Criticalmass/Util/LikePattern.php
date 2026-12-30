<?php declare(strict_types=1);

namespace App\Criticalmass\Util;

/**
 * Suchtext als Teil eines LIKE-Musters: kleingeschrieben, weil PostgreSQL
 * schreibungsempfindlich vergleicht (die Spalte dazu mit LOWER()), begrenzt in der
 * Laenge, und % _ \ stehen fuer sich selbst.
 */
final class LikePattern
{
    public const int MAX_LENGTH = 100;

    private function __construct()
    {
    }

    public static function escape(string $text): string
    {
        // Ungueltiges UTF-8 und Nullbytes lehnt PostgreSQL ab.
        $text = str_replace("\0", '', mb_scrub($text, 'UTF-8'));

        return addcslashes(mb_strtolower(mb_substr($text, 0, self::MAX_LENGTH)), '%_\\');
    }

    public static function contains(string $text): string
    {
        return '%' . self::escape($text) . '%';
    }
}
