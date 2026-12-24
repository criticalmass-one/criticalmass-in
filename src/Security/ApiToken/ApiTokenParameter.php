<?php declare(strict_types=1);

namespace App\Security\ApiToken;

use App\Entity\ApiToken;
use Symfony\Component\HttpFoundation\Request;

/**
 * Das API-Token als Parameter: GET /api/…?token=cm_…
 *
 * extractFrom() nimmt den Parameter aus der Anfrage heraus, bevor Router, Logs
 * und Controller sie sehen, und merkt sich den Wert an der Anfrage. Gelesen wird
 * er nur ueber ApiTokenRequestMatcher::extract().
 */
final class ApiTokenParameter
{
    public const string NAME = 'token';

    private const string SENT = '_api_token_parameter_sent';
    private const string VALUE = '_api_token_parameter';

    private function __construct()
    {
    }

    public static function extractFrom(Request $request): void
    {
        $server = $request->server->all();
        [$queryString, $values] = self::split((string) ($server['QUERY_STRING'] ?? ''));

        if ([] === $values) {
            return;
        }

        $server['QUERY_STRING'] = $queryString;

        if (isset($server['REDIRECT_QUERY_STRING'])) {
            $server['REDIRECT_QUERY_STRING'] = self::split((string) $server['REDIRECT_QUERY_STRING'])[0];
        }

        $uri = explode('?', (string) ($server['REQUEST_URI'] ?? ''), 2);

        if (isset($uri[1])) {
            $uri[1] = self::split($uri[1])[0];
            $server['REQUEST_URI'] = implode('?', array_filter($uri, static fn (string $part): bool => '' !== $part));
        }

        // Mit register_argc_argv steht die Abfrage auch hier.
        unset($server['argv'], $server['argc']);

        $query = $request->query->all();
        unset($query[self::NAME], $query[self::NAME . '_']);

        $attributes = [self::SENT => true] + $request->attributes->all();

        // Geschrieben wird nur mit der Kopfzeile. Die echte Methode zaehlt, nicht
        // eine ueberschriebene.
        if (\in_array($request->getRealMethod(), ['GET', 'HEAD'], true)) {
            // Leer heisst: mitgeschickt, aber ungueltig. Das endet in 401.
            $attributes[self::VALUE] = 1 === \count($values) && str_starts_with((string) $values[0], ApiToken::PREFIX) ? $values[0] : '';
        }

        // Setzt auch die gemerkte Adresse der Anfrage zurueck.
        $request->initialize($query, $request->request->all(), $attributes, $request->cookies->all(), $request->files->all(), $server, $request->getContent());
    }

    /**
     * Der Router nennt bei 404 den Referer in der Meldung und damit im Log. Er
     * kann von einem Aufruf mit Token stammen, auch auf Seiten ausserhalb von /api.
     */
    public static function cleanReferer(Request $request): void
    {
        $referer = explode('?', (string) $request->headers->get('Referer', ''), 2);

        if (!isset($referer[1])) {
            return;
        }

        [$query, $values] = self::split($referer[1]);

        if (!array_any($values, static fn (?string $value): bool => null === $value || str_starts_with($value, ApiToken::PREFIX))) {
            return;
        }

        $referer = $referer[0] . ('' === $query ? '' : '?' . $query);
        $request->headers->set('Referer', $referer);
        $request->server->set('HTTP_REFERER', $referer);
    }

    /** Der Parameter bleibt entfernt, meldet aber niemanden an. */
    public static function ignore(Request $request): void
    {
        $request->attributes->remove(self::VALUE);
    }

    public static function wasSent(Request $request): bool
    {
        return true === $request->attributes->get(self::SENT);
    }

    /** @return string|null leer, wenn ein unbrauchbares Token mitkam; null ohne Parameter */
    public static function value(Request $request): ?string
    {
        return $request->attributes->get(self::VALUE);
    }

    /**
     * Liest die rohe Abfrage: PHP fasst doppelte Parameter zusammen und macht aus
     * token[], %74oken und " token" denselben Namen.
     *
     * @return array{string, list<string|null>} die Abfrage ohne den Parameter und seine Werte, null statt einer Liste
     */
    private static function split(string $queryString): array
    {
        $rest = [];
        $values = [];

        foreach (explode('&', $queryString) as $pair) {
            [$name, $value] = array_map(urldecode(...), explode('=', $pair, 2)) + [1 => ''];
            $name = ltrim(explode("\0", $name, 2)[0], ' ');

            if (self::NAME === $name) {
                $values[] = $value;
            } elseif (str_starts_with($name, self::NAME . '[')) {
                $values[] = null;
            } else {
                $rest[] = $pair;
            }
        }

        return [implode('&', $rest), $values];
    }
}
