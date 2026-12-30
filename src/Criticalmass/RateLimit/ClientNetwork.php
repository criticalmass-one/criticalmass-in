<?php declare(strict_types=1);

namespace App\Criticalmass\RateLimit;

use Symfony\Component\HttpFoundation\Request;

/**
 * Schluessel fuer Ratenbegrenzer, die je Absender zaehlen.
 *
 * Eine IPv4-Adresse steht fuer sich. Bei IPv6 bekommt ein Anschluss aber ein
 * ganzes /64-Netz, also 2^64 Adressen: Wer je Anfrage eine neue Adresse
 * nimmt, umginge jede Drossel je Adresse (Fund G18 der Sicherheitspruefung
 * vom 21.12.2026). Gezaehlt wird deshalb je /64 — so macht es auch Symfonys
 * login_throttling (DefaultLoginRateLimiter).
 *
 * Jeder Ratenbegrenzer, der nach der Client-IP schluesselt, nimmt diese
 * Funktion statt Request::getClientIp().
 *
 * Wo sich alle Besucher eine gemeinsame Grenze teilen, zaehlt davor zusaetzlich
 * {@see self::wide()}: das Netz, das ein Anbieter ueblicherweise am Stueck vergibt
 * (IPv6 /48, IPv4 /24). Sonst fuellte ein einziger Anschluss mit vielen /64 die
 * gemeinsame Grenze allein.
 */
final class ClientNetwork
{
    public static function of(Request $request): string
    {
        return self::fromIp($request->getClientIp());
    }

    public static function wide(Request $request): string
    {
        return self::wideFromIp($request->getClientIp());
    }

    public static function wideFromIp(?string $ip): string
    {
        // Ohne „/64“, IPv4 in IPv6 schon ausgepackt.
        $address = explode('/', self::fromIp($ip))[0];
        $packed = false !== filter_var($address, \FILTER_VALIDATE_IP) ? inet_pton($address) : false;

        if (false === $packed) {
            return $address;
        }

        [$bytes, $suffix] = 4 === \strlen($packed) ? [3, '/24'] : [6, '/48'];

        return inet_ntop(str_pad(substr($packed, 0, $bytes), \strlen($packed), "\0")) . $suffix;
    }

    public static function fromIp(?string $ip): string
    {
        $ip ??= '';

        if (false === filter_var($ip, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6)) {
            return $ip;
        }

        $packed = inet_pton($ip);

        if (false === $packed) {
            return $ip;
        }

        // IPv4 in IPv6 (::ffff:1.2.3.4) ist eine einzelne IPv4-Adresse.
        if (str_starts_with($packed, "\0\0\0\0\0\0\0\0\0\0\xFF\xFF")) {
            return (string) inet_ntop(substr($packed, 12));
        }

        return inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8)) . '/64';
    }
}
