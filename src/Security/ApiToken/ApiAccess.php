<?php declare(strict_types=1);

namespace App\Security\ApiToken;

/**
 * Nennt, was ein API-Endpunkt verlangt: ein freigegebenes Recht, einen eigenen
 * Dienst (serviceOnly) oder, ohne Angabe, gar nichts. Jeder Endpunkt muss das
 * Attribut tragen (ApiAccessDeclarationTest); fehlt es, gilt er als gesperrt.
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final readonly class ApiAccess
{
    public function __construct(
        public ?ApiScope $scope = null,
        public bool $serviceOnly = false,
    ) {
    }
}
