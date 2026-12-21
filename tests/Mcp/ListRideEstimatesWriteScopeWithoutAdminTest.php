<?php declare(strict_types=1);

namespace Tests\Mcp;

/**
 * F29: Ein Nicht-Admin, der estimate:write anfragt, bekommt dadurch keine
 * Details fremder Schaetzungen (Schreibrechte erhalten nur Administratoren).
 */
final class ListRideEstimatesWriteScopeWithoutAdminTest extends ListRideEstimatesPrivacyTest
{
    protected function listEstimates(string $scope = 'ride:read'): array
    {
        return parent::listEstimates('ride:read estimate:write');
    }
}
