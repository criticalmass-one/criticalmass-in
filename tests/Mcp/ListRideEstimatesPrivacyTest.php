<?php declare(strict_types=1);

namespace Tests\Mcp;

use App\Entity\City;
use App\Entity\Ride;
use App\Entity\RideEstimate;
use App\Entity\User;

/**
 * F29: list_ride_estimates nennt Standort und Benutzername nur bei eigenen
 * Schaetzungen; Administratoren sehen fremde Details nur mit estimate:write im
 * Token (ListRideEstimatesAdminTest).
 */
class ListRideEstimatesPrivacyTest extends AbstractMcpTestCase
{
    protected const float LATITUDE = 53.5492801;
    protected const float LONGITUDE = 9.9795893;

    private ?string $lastCitySlug = null;

    public function testListShowsDetailsOnlyWhereAllowed(): void
    {
        [$foreign, $own, $foreignUser] = $this->createEstimates();

        $entries = $this->listEstimates();

        self::assertSame(321, $entries[$foreign->getId()]['estimation']);
        $this->assertForeignEntry($entries[$foreign->getId()], $foreignUser);

        self::assertSame(self::LATITUDE, $entries[$own->getId()]['latitude']);
        self::assertSame(self::LONGITUDE, $entries[$own->getId()]['longitude']);
        self::assertSame('mcp-tester', $entries[$own->getId()]['user']);
    }

    public function testEstimateWithoutUserShowsNoDetails(): void
    {
        $ride = $this->createRide($this->createCity());
        $anonymous = $this->estimateBy($ride, null, 77);
        $this->em()->flush();

        $entry = $this->listEstimates()[$anonymous->getId()];

        self::assertSame(77, $entry['estimation']);
        self::assertArrayNotHasKey('latitude', $entry);
        self::assertArrayNotHasKey('longitude', $entry);
        self::assertArrayNotHasKey('user', $entry);
    }

    /**
     * @param array<string, mixed> $entry
     */
    protected function assertForeignEntry(array $entry, User $foreignUser): void
    {
        self::assertArrayNotHasKey('latitude', $entry);
        self::assertArrayNotHasKey('longitude', $entry);
        self::assertArrayNotHasKey('user', $entry);
        self::assertStringNotContainsString($foreignUser->getUsername(), json_encode($entry, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array{RideEstimate, RideEstimate, User}
     */
    protected function createEstimates(): array
    {
        $ride = $this->createRide($this->createCity());

        $foreignUser = new User();
        $foreignUser->setUsername('fremde-schaetzerin-' . substr(md5(uniqid('', true)), 0, 8));
        $foreignUser->setEmail(uniqid('mcp-foreign-', true) . '@example.org');
        $foreignUser->setEnabled(true);
        $this->em()->persist($foreignUser);

        $foreign = $this->estimateBy($ride, $foreignUser, 321);
        $own = $this->estimateBy($ride, $this->user, 123);
        $this->em()->flush();

        return [$foreign, $own, $foreignUser];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function listEstimates(string $scope = 'ride:read'): array
    {
        $token = $this->obtainAccessToken($scope);
        $result = $this->callTool($token, 'list_ride_estimates', [
            'citySlug' => (string) $this->lastCitySlug,
            'rideIdentifier' => '2026-09-01',
        ]);

        self::assertFalse($result['isError'], $result['text']);

        return array_column($result['json']['estimates'], null, 'id');
    }

    protected function createCity(string $name = 'Teststadt', ?string $slug = null): City
    {
        $city = parent::createCity($name, $slug);
        $this->lastCitySlug = $city->getMainSlugString();

        return $city;
    }

    protected function estimateBy(Ride $ride, ?User $user, int $participants): RideEstimate
    {
        $estimate = (new RideEstimate())
            ->setRide($ride)
            ->setUser($user)
            ->setEstimatedParticipants($participants)
            ->setLatitude(self::LATITUDE)
            ->setLongitude(self::LONGITUDE)
            ->setDateTime(new \DateTime('2026-09-01 19:30:00'))
            ->setSource('test');
        $this->em()->persist($estimate);

        return $estimate;
    }
}
