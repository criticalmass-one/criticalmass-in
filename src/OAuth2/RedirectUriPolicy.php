<?php declare(strict_types=1);

namespace App\OAuth2;

/**
 * Welche redirect_uris ein OAuth2-Client haben darf, und welcher Host dem
 * Nutzer dafür angezeigt wird (Fund F5).
 *
 * Erlaubt sind https-Adressen und http nur an die eigene Maschine (Loopback,
 * RFC 8252), jeweils ohne Fragment, ohne Zugangsdaten und ohne Backslash.
 * Sonst zeigte die Consent-Seite einen anderen Host an als den, der den Code
 * bekommt: `https://evil.example\@claude.ai/cb` liest PHP als Host claude.ai,
 * der Browser schickt den Code nach WHATWG aber an evil.example.
 *
 * Gilt bei der Registrierung und beim Autorisieren — dort auch für Clients,
 * die vor dieser Regel angelegt wurden.
 */
final class RedirectUriPolicy
{
    public const int MAX_LENGTH = 512;
    private const array LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '[::1]'];

    /**
     * Liefert den Grund, warum die Adresse nicht taugt, oder null.
     */
    public static function problem(mixed $uri): ?string
    {
        if (!is_string($uri) || '' === $uri) {
            return 'Every redirect_uri must be a non-empty string.';
        }

        if (strlen($uri) > self::MAX_LENGTH) {
            return sprintf('A redirect_uri may have at most %d characters.', self::MAX_LENGTH);
        }

        if (1 === preg_match('/[\x00-\x20\x7f\\\\]/', $uri)) {
            return 'A redirect_uri must not contain whitespace, control characters or backslashes.';
        }

        $parts = parse_url($uri);

        if (false === $parts || !isset($parts['scheme'], $parts['host']) || '' === $parts['host']) {
            return 'A redirect_uri must be an absolute URL.';
        }

        if (isset($parts['fragment']) || str_contains($uri, '#')) {
            return 'A redirect_uri must not contain a fragment.';
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'A redirect_uri must not contain credentials.';
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);

        // Nur Hostnamen und IP-Adressen: was Browser und PHP anders lesen
        // könnten (Prozentzeichen, Umlaute, Sonderzeichen), kommt nicht durch.
        if (1 !== preg_match('/^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*|\[[0-9a-f:.]+\])$/', $host)) {
            return 'A redirect_uri must name a plain host name or IP address.';
        }

        if ('https' === $scheme) {
            return null;
        }

        if ('http' === $scheme && in_array($host, self::LOOPBACK_HOSTS, true)) {
            return null;
        }

        return 'A redirect_uri must use https, or http on a loopback address.';
    }

    public static function isAllowed(mixed $uri): bool
    {
        return null === self::problem($uri);
    }

    /**
     * Der Host (mit Port), an den der Code tatsächlich geht. Für eine Adresse,
     * die der Regel nicht genügt, die ganze Adresse — dann sieht der Nutzer,
     * was wirklich dasteht, statt eines womöglich vorgetäuschten Hosts.
     */
    public static function displayHost(string $uri): string
    {
        if (!self::isAllowed($uri)) {
            return $uri;
        }

        $host = (string) parse_url($uri, PHP_URL_HOST);
        $port = parse_url($uri, PHP_URL_PORT);

        return mb_strtolower($host) . (is_int($port) ? ':' . $port : '');
    }
}
