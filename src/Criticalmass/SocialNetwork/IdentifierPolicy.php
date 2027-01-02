<?php declare(strict_types=1);

namespace App\Criticalmass\SocialNetwork;

use App\Criticalmass\Util\SafeUrl;

/**
 * Welche Kennung eines Social-Media-Profils hier gespeichert und an feeds
 * weitergegeben wird, egal ob sie von der Webseite, aus der API, vom MCP oder aus
 * dem Sammellauf migrate-to-feeds kommt.
 *
 * Zulaessig sind
 * - eine vollstaendige http(s)-Adresse, deren Host ein oeffentlicher Name ist
 *   (keine IP-Adresse, kein Name ohne Punkt, keine interne Endung, kein Dienst,
 *   der IP-Adressen in Namen abbildet),
 * - ein Mastodon-Handle "@nutzer@instanz.tld" (die Form, die feeds fuer mastodon
 *   ausdruecklich vorsieht),
 * - fuer das Netzwerk bluesky_profile ein blosses Handle "name.bsky.social".
 *
 * Geprueft wird nur der Text, der Hostname wird nicht aufgeloest. Die Zieladresse
 * nach der Aufloesung und nach Weiterleitungen prueft feeds beim Abruf.
 */
final class IdentifierPolicy
{
    public const string BLUESKY_NETWORK = 'bluesky_profile';

    public const int MAX_LENGTH = 255;

    /** Endungen, die im oeffentlichen DNS nicht vergeben sind oder ins eigene Netz zeigen. */
    private const array INTERNAL_SUFFIXES = [
        'localhost', 'localdomain', 'local', 'internal', 'intranet', 'private', 'corp', 'home', 'home.arpa', 'lan',
        'test', 'example', 'invalid', 'onion', 'arpa', 'fritz.box',
    ];

    /** Dienste, deren Namen auf eine im Namen genannte oder auf die eigene Adresse zeigen. */
    private const array ADDRESS_SUFFIXES = [
        'nip.io', 'sslip.io', 'xip.io', 'traefik.me', 'localtest.me', 'lvh.me', 'vcap.me', 'lacolhost.com',
    ];

    private function __construct()
    {
    }

    /**
     * Entfernt Leerzeichen am Rand und ergaenzt bei "instagram.com/xyz" das Schema.
     */
    public static function normalize(string $identifier, ?string $network): string
    {
        $identifier = trim($identifier);

        if (self::BLUESKY_NETWORK === $network && self::isBlueskyHandle($identifier)) {
            return $identifier;
        }

        if (1 === preg_match('#^(www\.)?[a-z0-9-]+(\.[a-z0-9-]+)+(/\S*)?$#i', $identifier)) {
            return 'https://' . $identifier;
        }

        return $identifier;
    }

    public static function isAcceptable(string $identifier, ?string $network): bool
    {
        if (mb_strlen($identifier) > self::MAX_LENGTH) {
            return false;
        }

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
        // Umlautdomains und Schreibweisen mit Sonderziffern in die Form bringen, die
        // auch aufgeloest wird. idn_to_ascii kennt keine Unterstriche, reine
        // ASCII-Namen bleiben deshalb, wie sie sind.
        if (1 === preg_match('/[^\x00-\x7F]/', $host)) {
            $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);

            if (false === $ascii) {
                return false;
            }

            $host = $ascii;
        }

        $host = rtrim(strtolower($host), '.');

        if ('' === $host || str_starts_with($host, '[') || false !== filter_var($host, FILTER_VALIDATE_IP)) {
            return false;
        }

        // Alles andere, etwa Prozentzeichen, liest der abrufende Client womoeglich anders.
        if (1 !== preg_match('/^[a-z0-9._-]+$/D', $host) || !str_contains($host, '.')) {
            return false;
        }

        foreach ([...self::INTERNAL_SUFFIXES, ...self::ADDRESS_SUFFIXES] as $suffix) {
            if ($host === $suffix || str_ends_with($host, '.' . $suffix)) {
                return false;
            }
        }

        // Nur Zahlen (dezimal, oktal, hex) zwischen den Punkten waeren eine
        // verkappte IPv4-Adresse wie "127.1" oder "0x7f.1".
        return 1 !== preg_match('/^(0x[0-9a-f]*|[0-9]+)(\.(0x[0-9a-f]*|[0-9]+))*$/i', $host);
    }
}
