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
 */
final class ClientNetwork
{
    public static function of(Request $request): string
    {
        return self::fromIp($request->getClientIp());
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
