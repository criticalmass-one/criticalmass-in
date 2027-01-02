<?php declare(strict_types=1);

namespace App\Criticalmass\Upload\Naming;

/**
 * Bringt den Dateinamen aus einem Upload in die Form, in der er gespeichert und angezeigt
 * wird: gültiges UTF-8 ohne Steuerzeichen und Pfad, höchstens so lang wie die Spalte.
 * Die Endung bleibt beim Kürzen erhalten, an ihr haengt das Format.
 */
final class OriginalFilename
{
    /** Länge der Spalten `original_name` und `name`. */
    public const int MAX_LENGTH = 255;

    private function __construct()
    {
    }

    public static function clean(string $name): string
    {
        $name = mb_scrub($name, 'UTF-8');
        $name = (string) preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', '', $name);
        $name = trim(substr($name, (int) strrpos('/' . str_replace('\\', '/', $name), '/')));

        if (mb_strlen($name) <= self::MAX_LENGTH) {
            return $name;
        }

        // Auch zwei Endungen, etwa „.gpx.gz“.
        $extension = 1 === preg_match('/(?:\.[a-z0-9]{1,8}){1,2}$/iD', $name, $match) ? $match[0] : '';

        return mb_substr($name, 0, self::MAX_LENGTH - mb_strlen($extension)) . $extension;
    }
}
