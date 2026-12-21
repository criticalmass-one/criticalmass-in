<?php declare(strict_types=1);

namespace App\Criticalmass\Util;

use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;

/**
 * Schluessel fuer IP-basierte Ratenbegrenzer (F12).
 *
 * Ein IPv6-Anschluss bekommt mindestens ein ganzes /64. Wer je Anfrage eine neue
 * Adresse daraus nimmt, faengt mit der vollen Adresse als Schluessel jedes Mal
 * mit einem leeren Eimer an. IPv6 zaehlt deshalb je /64-Praefix, IPv4 je Adresse.
 */
final class ClientIpKey
{
    public static function fromRequest(Request $request): string
    {
        return self::fromIp($request->getClientIp());
    }

    public static function fromIp(?string $ip): string
    {
        if (null === $ip || '' === $ip || false === @inet_pton(trim($ip, '[]'))) {
            return 'unknown';
        }

        if (!str_contains($ip, ':')) {
            return $ip;
        }

        return IpUtils::anonymize($ip, 0, 8) . '/64';
    }
}
