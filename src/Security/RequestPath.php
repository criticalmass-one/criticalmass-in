<?php declare(strict_types=1);

namespace App\Security;

use Symfony\Component\HttpFoundation\Request;

/**
 * Vergleicht den Pfad einer Anfrage so, wie ihn auch Router und access_control
 * sehen: dekodiert. Request::getPathInfo() liefert ihn dagegen, wie er
 * geschickt wurde.
 */
final class RequestPath
{
    private function __construct()
    {
    }

    public static function isApi(Request $request): bool
    {
        return self::startsWith($request, '/api/');
    }

    public static function startsWith(Request $request, string $prefix): bool
    {
        return str_starts_with(rawurldecode($request->getPathInfo()), $prefix);
    }
}
