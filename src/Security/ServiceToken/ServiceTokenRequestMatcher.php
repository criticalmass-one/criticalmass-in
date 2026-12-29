<?php declare(strict_types=1);

namespace App\Security\ServiceToken;

use App\Security\RequestPath;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;

/**
 * Waehlt die Firewall `api_service` aus: schreibende Anfragen auf /api, die das
 * Dienst-Token mitschicken. Alles andere — Lesezugriffe und Schreibzugriffe aus
 * dem Browser mit Sitzung — laeuft weiter ueber die Firewall `main`.
 */
final class ServiceTokenRequestMatcher implements RequestMatcherInterface
{
    private const WRITE_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    public function matches(Request $request): bool
    {
        return RequestPath::isApi($request)
            && \in_array($request->getMethod(), self::WRITE_METHODS, true)
            && ServiceToken::wirdMitgeschickt($request);
    }
}
