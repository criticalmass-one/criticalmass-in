<?php declare(strict_types=1);

namespace App\Security\ApiToken;

use Symfony\Component\HttpFoundation\Request;

/**
 * Die einzige Abfrage, die ohne Token frei bleibt: die Touren eines Monats im
 * Umkreis eines Punktes, wie sie Karten-Apps stellen.
 *
 *     GET /api/ride?centerLatitude=…&centerLongitude=…&radius=…&year=…&month=…[&extended=true]
 *
 * Die Antwort enthaelt nur die Felder aus Ride::PUBLIC_LIST_GROUP, mit
 * `extended` dazu Ride::PUBLIC_EXTENDED_LIST_GROUP.
 * Alles andere braucht ein Token: weitere, fehlende, leere oder doppelte
 * Parameter, Listen (year[]=2026) und Werte ausserhalb der Grenzen.
 */
final class PublicRideQuery
{
    public const int MAX_RADIUS = 20;
    public const int MIN_YEAR = 1990;
    public const string PATH = '/api/ride';

    private const string ROUTE = 'caldera_criticalmass_rest_ride_list';
    private const array REQUIRED = ['centerLatitude', 'centerLongitude', 'radius', 'year', 'month'];
    private const array OPTIONAL = ['extended'];

    /** Apps schreiben kleine Werte auch als 5.0e-05. */
    private const string DECIMAL = '/^-?\d{1,5}(\.\d{1,20})?([eE]-?\d{1,2})?$/D';

    private function __construct()
    {
    }

    public static function matches(Request $request): bool
    {
        if (self::ROUTE !== $request->attributes->get('_route') || !\in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return false;
        }

        $parameters = self::parameters($request);

        return null !== $parameters
            && self::isBetween($parameters['centerLatitude'], -90, 90)
            && self::isBetween($parameters['centerLongitude'], -180, 180)
            && self::isBetween($parameters['radius'], 0, self::MAX_RADIUS) && (float) $parameters['radius'] > 0
            // Bei frueheren Jahren laesst DataQuery den Zeitfilter weg (YearQuery).
            && 1 === preg_match('/^[1-9]\d{3}$/D', $parameters['year']) && (int) $parameters['year'] >= self::MIN_YEAR
            && 1 === preg_match('/^(0?[1-9]|1[0-2])$/D', $parameters['month'])
            && \in_array($parameters['extended'] ?? 'true', ['true', 'false', '1', '0'], true);
    }

    /**
     * Liest die rohe Abfrage, weil PHP doppelte Parameter stillschweigend
     * zusammenfasst.
     *
     * @return array<string, string>|null null, wenn ein Name fehlt, fremd ist oder mehrfach vorkommt
     */
    private static function parameters(Request $request): ?array
    {
        $parameters = [];

        foreach (explode('&', (string) $request->server->get('QUERY_STRING')) as $pair) {
            [$name, $value] = array_map('urldecode', explode('=', $pair, 2)) + [1 => ''];

            if (isset($parameters[$name]) || !\in_array($name, [...self::REQUIRED, ...self::OPTIONAL], true)) {
                return null;
            }

            $parameters[$name] = $value;
        }

        if ([] !== array_diff(self::REQUIRED, array_keys($parameters))) {
            return null;
        }

        // Geprueft ist damit genau das, was der Endpunkt auswertet.
        return $parameters === $request->query->all() ? $parameters : null;
    }

    private static function isBetween(string $value, int $min, int $max): bool
    {
        return 1 === preg_match(self::DECIMAL, $value) && (float) $value >= $min && (float) $value <= $max;
    }
}
