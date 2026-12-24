<?php declare(strict_types=1);

namespace App\Security\ApiToken;

use App\Entity\ApiToken;
use App\Security\RequestPath;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;

/**
 * Waehlt die Firewall `api_token` aus: Anfragen auf /api mit einem unserer
 * Tokens. Andere Bearer-Tokens laufen wie bisher ueber `main`.
 */
final class ApiTokenRequestMatcher implements RequestMatcherInterface
{
    private const string SCHEME = 'Bearer ';

    public function matches(Request $request): bool
    {
        return RequestPath::isApi($request) && null !== self::extract($request);
    }

    public static function extract(Request $request): ?string
    {
        $header = (string) $request->headers->get('Authorization', '');

        if (0 !== strncasecmp($header, self::SCHEME, \strlen(self::SCHEME))) {
            return null;
        }

        $token = trim(substr($header, \strlen(self::SCHEME)));

        return str_starts_with($token, ApiToken::PREFIX) ? $token : null;
    }
}
