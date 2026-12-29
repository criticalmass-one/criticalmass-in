<?php declare(strict_types=1);

namespace App\Criticalmass\SocialNetwork;

use App\Criticalmass\Util\SafeUrl;

/**
 * Welche Kennung eines Social-Media-Profils das Webformular und der Sammellauf
 * migrate-to-feeds an feeds weitergeben (F10).
 *
 * Zulaessig sind
 * - eine vollstaendige http(s)-Adresse, deren Host ein Name mit Punkt ist
 *   (keine IP-Adresse, kein "localhost", kein Name ohne Punkt),
 * - ein Mastodon-Handle "@nutzer@instanz.tld" (die Form, die feeds fuer mastodon
 *   ausdruecklich vorsieht),
 * - fuer das Netzwerk bluesky_profile ein blosses Handle "name.bsky.social".
 *
 * Das ist eine Plausibilitaetspruefung des Textes, KEIN Schutz gegen SSRF: Der
 * Hostname wird nicht aufgeloest. Namen wie "127.0.0.1.nip.io" oder
 * "localtest.me", die auf eine interne Adresse zeigen, gehen durch. Den Abruf
 * interner Adressen muss feeds selbst verhindern (Ziel-IP nach der Aufloesung
 * pruefen, auch nach Weiterleitungen).
 */
final class IdentifierPolicy
{
    public const string BLUESKY_NETWORK = 'bluesky_profile';

    private function __construct()
    {
    }

    public static function isAcceptable(string $identifier, ?string $network): bool
    {
        if (self::isMastodonHandle($identifier)) {
            return true;
        }

        if (self::BLUESKY_NETWORK === $network && self::isBlueskyHandle($identifier)) {
            return true;
        }

        return self::isPublicHttpUrl($identifier);
    }

    public static function isPublicHttpUrl(string $url): bool
    {
        if (!SafeUrl::isSafe($url) || 1 === preg_match('/\s/u', $url)) {
            return false;
        }

        $host = parse_url($url, PHP_URL_HOST);

        if (!is_string($host) || '' === $host) {
            return false;
        }

        return self::isPublicHostname($host);
    }

    /**
     * "@nutzer@instanz.tld" oder "nutzer@instanz.tld".
     */
    public static function isMastodonHandle(string $identifier): bool
    {
        if (1 !== preg_match('/^@?[a-z0-9._%+\-]+@([a-z0-9.\-]+\.[a-z]{2,})$/i', $identifier, $matches)) {
            return false;
        }

        return self::isPublicHostname($matches[1]);
    }

    /**
     * Ein Bluesky-Handle ist ein Domainname ohne Schema und ohne Pfad.
     */
    public static function isBlueskyHandle(string $identifier): bool
    {
        if (1 !== preg_match('/^[a-z0-9\-]+(\.[a-z0-9\-]+)*\.[a-z]{2,}$/i', $identifier)) {
            return false;
        }

        return self::isPublicHostname($identifier);
    }

    public static function isPublicHostname(string $host): bool
    {
        $host = rtrim(strtolower($host), '.');

        if ('' === $host || str_starts_with($host, '[') || false !== filter_var($host, FILTER_VALIDATE_IP)) {
            return false;
        }

        if (!str_contains($host, '.') || 'localhost' === $host || str_ends_with($host, '.localhost')) {
            return false;
        }

        // Nur Zahlen (dezimal, oktal, hex) zwischen den Punkten waeren eine
        // verkappte IPv4-Adresse wie "127.1" oder "0x7f.1".
        return 1 !== preg_match('/^(0x[0-9a-f]*|[0-9]+)(\.(0x[0-9a-f]*|[0-9]+))*$/i', $host);
    }
}
