<?php declare(strict_types=1);

namespace App\Security\ApiToken;

/**
 * Nennt, was ein API-Endpunkt verlangt: ein freigegebenes Recht oder einen
 * eigenen Dienst (serviceOnly). Jeder Endpunkt muss das Attribut mit einer der
 * beiden Angaben tragen (ApiAccessDeclarationTest); sonst gilt er als gesperrt.
 * Was ohne Token frei bleibt, steht allein in PublicRideQuery.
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
