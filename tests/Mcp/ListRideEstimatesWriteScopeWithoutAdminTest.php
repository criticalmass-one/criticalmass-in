<?php declare(strict_types=1);

namespace Tests\Mcp;

/**
 * estimate:write allein zeigt keine Details fremder Schaetzungen, wenn das Konto
 * kein Administrator ist.
 */
final class ListRideEstimatesWriteScopeWithoutAdminTest extends ListRideEstimatesPrivacyTest
{
    protected function listEstimates(string $scope = 'estimate:read'): array
    {
        return parent::listEstimates('estimate:read estimate:write');
    }
}
