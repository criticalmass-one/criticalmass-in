<?php declare(strict_types=1);

namespace App\Security\ServiceToken;

use Symfony\Component\HttpFoundation\Request;

/**
 * Das vereinbarte Token, mit dem sich die eigenen Hintergrunddienste
 * (activity, weather-fetcher, ride-generator) an /api ausweisen.
 *
 * Ein leer konfiguriertes Token gilt nie als Uebereinstimmung — sonst wuerde
 * eine vergessene Konfiguration jeden Absender durchwinken.
 */
final class ServiceToken
{
    public const HEADER = 'X-Criticalmass-Token';

    public function __construct(
        private readonly string $eigenerDienstToken = '',
    ) {
    }

    public static function wirdMitgeschickt(Request $request): bool
    {
        return '' !== (string) $request->headers->get(self::HEADER, '');
    }

    public function istGueltig(Request $request): bool
    {
        if ('' === $this->eigenerDienstToken) {
            return false;
        }

        $mitgeschickt = (string) $request->headers->get(self::HEADER, '');

        if ('' === $mitgeschickt) {
            return false;
        }

        return hash_equals($this->eigenerDienstToken, $mitgeschickt);
    }
}
