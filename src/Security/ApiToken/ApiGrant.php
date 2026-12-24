<?php declare(strict_types=1);

namespace App\Security\ApiToken;

use Symfony\Component\HttpFoundation\Request;

/**
 * Merkt an der Anfrage, dass ein geprueftes Token den Endpunkt lesen darf: ein
 * API-Token mit freigegebenem Recht oder das Dienst-Token. Gesetzt wird das nur
 * im ApiAccessSubscriber; davon haengen die hoeheren Obergrenzen fuer `size` ab
 * und bei eingeschalteter Lesesperre die vollen Felder in /api/ride.
 */
final class ApiGrant
{
    private const string ATTRIBUTE = '_api_granted';

    private function __construct()
    {
    }

    public static function grant(Request $request): void
    {
        $request->attributes->set(self::ATTRIBUTE, true);
    }

    public static function isGranted(Request $request): bool
    {
        return true === $request->attributes->get(self::ATTRIBUTE);
    }
}
