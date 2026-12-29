<?php declare(strict_types=1);

namespace Tests\Mcp;

use App\Entity\User;

/**
 * Administratoren sehen Standort und Benutzername fremder Schaetzungen nur, wenn
 * das Token zusaetzlich estimate:write traegt.
 */
final class ListRideEstimatesAdminTest extends ListRideEstimatesPrivacyTest
{
    protected function userRoles(): array
    {
        return ['ROLE_ADMIN'];
    }

    public function testAdminTokenWithEstimateWriteSeesForeignDetails(): void
    {
        [$foreign, , $foreignUser] = $this->createEstimates();

        $entry = $this->listEstimates('estimate:read estimate:write')[$foreign->getId()];

        self::assertSame(self::LATITUDE, $entry['latitude']);
        self::assertSame(self::LONGITUDE, $entry['longitude']);
        self::assertSame($foreignUser->getUsername(), $entry['user']);
    }

    public function testAdminTokenWithEstimateWriteGetsNullUserForEstimateWithoutUser(): void
    {
        $ride = $this->createRide($this->createCity());
        $anonymous = $this->estimateBy($ride, null, 77);
        $this->em()->flush();

        $entry = $this->listEstimates('estimate:read estimate:write')[$anonymous->getId()];

        self::assertSame(self::LATITUDE, $entry['latitude']);
        self::assertArrayHasKey('user', $entry);
        self::assertNull($entry['user']);
    }
}
