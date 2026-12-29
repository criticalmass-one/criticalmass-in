<?php declare(strict_types=1);

namespace App\Security\ApiToken;

use App\Entity\ApiToken;
use App\Security\RequestPath;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;

/**
 * Waehlt die Firewall `api_token` aus: Anfragen auf /api mit einem unserer
 * Tokens, in der Kopfzeile oder beim Lesen als Parameter (ApiTokenParameter).
 * Andere Bearer-Tokens laufen wie bisher ueber `main`.
 */
final class ApiTokenRequestMatcher implements RequestMatcherInterface
{
    private const string SCHEME = 'Bearer ';

    public function matches(Request $request): bool
    {
        return RequestPath::isApi($request) && null !== self::extract($request);
    }

    /**
     * Die Kopfzeile geht vor. Leer heisst: ein unbrauchbares Token kam als
     * Parameter mit, die Anmeldung muss scheitern.
     */
    public static function extract(Request $request): ?string
    {
        return self::fromHeader($request) ?? ApiTokenParameter::value($request);
    }

    /** Traegt allein der Parameter die Anmeldung? */
    public static function usesParameter(Request $request): bool
    {
        return null === self::fromHeader($request) && null !== ApiTokenParameter::value($request);
    }

    private static function fromHeader(Request $request): ?string
    {
        $header = (string) $request->headers->get('Authorization', '');

        if (0 !== strncasecmp($header, self::SCHEME, \strlen(self::SCHEME))) {
            return null;
        }

        $token = trim(substr($header, \strlen(self::SCHEME)));

        return str_starts_with($token, ApiToken::PREFIX) ? $token : null;
    }
}
