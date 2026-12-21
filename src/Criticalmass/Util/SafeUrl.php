<?php declare(strict_types=1);

namespace App\Criticalmass\Util;

/**
 * Zentrale Pruefung fuer Adressen, die aus Nutzer- oder Fremddaten in ein
 * href/src gelangen (Feed-Beitraege, Profiladressen, Blog-Feed, ...).
 *
 * Twig maskiert Anfuehrungszeichen, laesst ein "javascript:" aber durch. Deshalb
 * gilt hier eine Positivliste: absolute Adressen nur mit http/https und Host,
 * dazu (auf Wunsch) seiteninterne Adressen, die mit "/", "?" oder "#" beginnen.
 * Alles andere -- javascript:, data:, vbscript:, Steuerzeichen, "//host" --
 * wird verworfen.
 */
final class SafeUrl
{
    private function __construct()
    {
    }

    /**
     * Liefert die Adresse unveraendert (nur getrimmt) zurueck, wenn sie sicher
     * ist, sonst null.
     */
    public static function sanitize(?string $url, bool $allowRelative = false): ?string
    {
        if (null === $url) {
            return null;
        }

        $url = trim($url);

        if ('' === $url) {
            return null;
        }

        // Browser entfernen Tabs und Zeilenumbrueche aus Adressen, bevor sie das
        // Schema lesen ("java\tscript:"); Steuerzeichen haben in einer Adresse
        // nichts verloren.
        if (1 === preg_match('/[\x00-\x1F\x7F]/', $url)) {
            return null;
        }

        if ($allowRelative && self::isLocal($url)) {
            return $url;
        }

        if (1 !== preg_match('#^https?://#i', $url)) {
            return null;
        }

        $parts = parse_url($url);

        if (false === $parts || !isset($parts['scheme'], $parts['host']) || '' === $parts['host']) {
            return null;
        }

        if (!in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return null;
        }

        return $url;
    }

    public static function isSafe(?string $url, bool $allowRelative = false): bool
    {
        return null !== self::sanitize($url, $allowRelative);
    }

    private static function isLocal(string $url): bool
    {
        if (str_starts_with($url, '?') || str_starts_with($url, '#')) {
            return true;
        }

        // "/pfad" ja, "//host" und "/\host" nicht: Beides fuehrt Browser auf
        // einen fremden Host.
        return str_starts_with($url, '/')
            && !str_starts_with($url, '//')
            && !str_starts_with($url, '/\\');
    }
}
