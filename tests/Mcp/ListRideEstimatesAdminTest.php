<?php declare(strict_types=1);

namespace Tests\Mcp;

use App\Entity\User;

/**
 * F29: Das league-Bundle gibt jedem OAuth-Token die Rollen des Kontos mit. Ein
 * Administrator, der einem Client nur ride:read erlaubt, darf diesem Client
 * deshalb nicht Ort und Verfasser fremder Schaetzungen ausliefern. Erst mit
 * estimate:write (das nur Administratoren freigeben koennen und mit dem sie jede
 * Schaetzung ohnehin aendern duerfen) kommen die Details dazu.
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

        $entry = $this->listEstimates('ride:read estimate:write')[$foreign->getId()];

        self::assertSame(self::LATITUDE, $entry['latitude']);
        self::assertSame(self::LONGITUDE, $entry['longitude']);
        self::assertSame($foreignUser->getUsername(), $entry['user']);
    }

    public function testAdminTokenWithEstimateWriteGetsNullUserForEstimateWithoutUser(): void
    {
        $ride = $this->createRide($this->createCity());
        $anonymous = $this->estimateBy($ride, null, 77);
        $this->em()->flush();

        $entry = $this->listEstimates('ride:read estimate:write')[$anonymous->getId()];

        self::assertSame(self::LATITUDE, $entry['latitude']);
        self::assertArrayHasKey('user', $entry);
        self::assertNull($entry['user']);
    }
}
