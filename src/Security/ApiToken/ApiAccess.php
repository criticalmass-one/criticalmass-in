<?php declare(strict_types=1);

namespace App\Security\ApiToken;

/**
 * Nennt, was ein lesender API-Endpunkt verlangt: ein freigegebenes Recht oder,
 * ohne Angabe, gar nichts. Jeder lesende Endpunkt muss das Attribut tragen
 * (ApiAccessDeclarationTest); fehlt es, gilt er als gesperrt.
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final readonly class ApiAccess
{
    public function __construct(
        public ?ApiScope $scope = null,
    ) {
    }
}
