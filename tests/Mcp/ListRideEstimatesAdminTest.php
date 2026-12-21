<?php declare(strict_types=1);

namespace Tests\Mcp;

use App\Entity\User;

/**
 * Administratoren sehen bei list_ride_estimates weiterhin Standort und
 * Benutzername jeder Schaetzung (F29).
 */
final class ListRideEstimatesAdminTest extends ListRideEstimatesPrivacyTest
{
    protected function userRoles(): array
    {
        return ['ROLE_ADMIN'];
    }

    protected function assertForeignEntry(array $entry, User $foreignUser): void
    {
        self::assertSame(self::LATITUDE, $entry['latitude']);
        self::assertSame(self::LONGITUDE, $entry['longitude']);
        self::assertSame($foreignUser->getUsername(), $entry['user']);
    }
}
