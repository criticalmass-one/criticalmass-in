<?php declare(strict_types=1);

namespace Tests\Controller\Api\EstimateApi;

use App\Entity\City;
use App\Entity\CitySlug;
use App\Entity\Ride;
use App\Entity\RideEstimate;
use App\Entity\User;
use App\Security\ApiToken\ApiScope;
use App\Security\ServiceToken\ServiceToken;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\Security\ApiToken\AbstractApiTokenTestCase;

/**
 * F29: Die Schaetzungsliste gab jedem anonymen Leser genauen Standort, Zeit und
 * Benutzernamen jeder Schaetzung aus. Oeffentlich bleibt nur, was fuer die
 * Teilnehmerzahl noetig ist.
 */
final class EstimateListPrivacyTest extends AbstractApiTokenTestCase
{
    private const string SERVICE_TOKEN = 'test-service-token';
    private const float LATITUDE = 53.5492801;
    private const float LONGITUDE = 9.9795893;

    private string $path;
    private RideEstimate $foreignEstimate;
    private RideEstimate $ownEstimate;
    private RideEstimate $userlessEstimate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createFixtures();
    }

    /**
     * boot() rollt die Transaktion zurueck; nach einem Neustart des Kernels
     * muessen die Daten deshalb neu angelegt werden.
     */
    private function createFixtures(): void
    {
        $slug = 'estimate-privacy-' . substr(md5(uniqid('', true)), 0, 12);

        $city = new City();
        $city->setCity('Schätzstadt');
        $city->setTitle('Critical Mass Schätzstadt');
        $city->setCreatedAt(new \DateTime());
        $this->em()->persist($city);
        $citySlug = (new CitySlug())->setSlug($slug)->setCity($city);
        $this->em()->persist($citySlug);
        $city->setMainSlug($citySlug);

        $ride = (new Ride())->setCity($city)->setDateTime(new \DateTime('2026-09-01 19:00:00'))->setTitle('Critical Mass');
        $this->em()->persist($ride);

        $this->foreignEstimate = $this->estimate($ride, $this->user(self::OTHER_USER), 321);
        $this->ownEstimate = $this->estimate($ride, $this->user(self::USER), 123);
        // Schaetzungen ohne Konto (anonym oder von einem Dienst angelegt)
        $this->userlessEstimate = $this->estimate($ride, null, 77);

        $this->em()->flush();

        $this->path = sprintf('/api/%s/2026-09-01/estimates', $slug);
    }

    #[TestDox('Anonymous readers get estimation, time and source, but neither coordinates nor user names')]
    public function testAnonymousListHidesLocationAndUser(): void
    {
        self::assertSame(200, $this->api('GET', $this->path));

        $entries = $this->entries();
        self::assertSame(321, $entries[$this->foreignEstimate->getId()]['estimation']);
        self::assertArrayHasKey('dateTime', $entries[$this->foreignEstimate->getId()]);
        self::assertSame('test', $entries[$this->foreignEstimate->getId()]['source']);

        foreach ($entries as $entry) {
            $this->assertNoDetails($entry);
        }

        $content = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString($this->user(self::OTHER_USER)->getUsername(), $content);
        self::assertStringNotContainsString('53.549', $content);
        self::assertStringNotContainsString('9.979', $content);
    }

    #[TestDox('Our own services (X-Criticalmass-Token) still get the full list')]
    public function testServiceTokenGetsDetails(): void
    {
        $this->client->setServerParameter('HTTP_' . strtoupper(str_replace('-', '_', ServiceToken::HEADER)), self::SERVICE_TOKEN);
        self::assertSame(200, $this->api('GET', $this->path));

        $this->assertDetails($this->entries()[$this->foreignEstimate->getId()], self::OTHER_USER);
    }

    #[TestDox('A wrong X-Criticalmass-Token gets the public list')]
    public function testWrongServiceTokenGetsPublicList(): void
    {
        $this->client->setServerParameter('HTTP_' . strtoupper(str_replace('-', '_', ServiceToken::HEADER)), 'falsch');
        self::assertSame(200, $this->api('GET', $this->path));

        $this->assertNoDetails($this->entries()[$this->foreignEstimate->getId()]);
    }

    #[TestDox('An API token with estimate:read gets the full list')]
    public function testApiTokenWithEstimateReadGetsDetails(): void
    {
        [, $plainToken] = $this->createApiToken([ApiScope::EstimateRead], [ApiScope::EstimateRead]);
        self::assertSame(200, $this->api('GET', $this->path, $plainToken));

        $this->assertDetails($this->entries()[$this->foreignEstimate->getId()], self::OTHER_USER);
    }

    #[TestDox('An API token without estimate:read sees details of its own estimate only')]
    public function testApiTokenWithoutEstimateReadSeesOwnDetailsOnly(): void
    {
        [, $plainToken] = $this->createApiToken([ApiScope::EstimateWrite], [ApiScope::EstimateWrite]);
        self::assertSame(200, $this->api('GET', $this->path, $plainToken));

        $entries = $this->entries();
        $this->assertDetails($entries[$this->ownEstimate->getId()], self::USER);
        $this->assertNoDetails($entries[$this->foreignEstimate->getId()]);
    }

    #[TestDox('An API token of an administrator does not inherit the admin role')]
    public function testAdminApiTokenWithoutEstimateReadGetsPublicList(): void
    {
        [, $plainToken] = $this->createApiToken([ApiScope::EstimateWrite], [ApiScope::EstimateWrite], self::ADMIN);
        self::assertSame(200, $this->api('GET', $this->path, $plainToken));

        $this->assertNoDetails($this->entries()[$this->foreignEstimate->getId()]);
    }

    #[TestDox('A logged-in user sees details of their own estimate only')]
    public function testLoggedInUserSeesOwnDetailsOnly(): void
    {
        $this->client->loginUser($this->user(self::USER), 'user');
        self::assertSame(200, $this->api('GET', $this->path));

        $entries = $this->entries();
        $this->assertDetails($entries[$this->ownEstimate->getId()], self::USER);
        $this->assertNoDetails($entries[$this->foreignEstimate->getId()]);
    }

    #[TestDox('A logged-in administrator gets the full list')]
    public function testLoggedInAdminGetsDetails(): void
    {
        $this->client->loginUser($this->user(self::ADMIN), 'user');
        self::assertSame(200, $this->api('GET', $this->path));

        $this->assertDetails($this->entries()[$this->foreignEstimate->getId()], self::OTHER_USER);
    }

    #[TestDox('An estimate without user shows no details to the public or to a logged-in user')]
    public function testUserlessEstimateWithoutPrivilegeShowsNoDetails(): void
    {
        self::assertSame(200, $this->api('GET', $this->path));
        $entry = $this->entries()[$this->userlessEstimate->getId()];
        self::assertSame(77, $entry['estimation']);
        $this->assertNoDetails($entry);

        $this->client->loginUser($this->user(self::USER), 'user');
        self::assertSame(200, $this->api('GET', $this->path));
        $this->assertNoDetails($this->entries()[$this->userlessEstimate->getId()]);
    }

    #[TestDox('Privileged readers get coordinates and user null for an estimate without user')]
    public function testUserlessEstimateWithPrivilegeHasNullUser(): void
    {
        [, $plainToken] = $this->createApiToken([ApiScope::EstimateRead], [ApiScope::EstimateRead]);
        self::assertSame(200, $this->api('GET', $this->path, $plainToken));

        $entry = $this->entries()[$this->userlessEstimate->getId()];
        self::assertSame(self::LATITUDE, $entry['latitude']);
        self::assertSame(self::LONGITUDE, $entry['longitude']);
        self::assertArrayHasKey('user', $entry);
        self::assertNull($entry['user']);
    }

    #[TestDox('With the read lock enabled: estimate:read gets details, others are rejected')]
    public function testEnforcedReadLock(): void
    {
        $this->boot(true);
        $this->createFixtures();

        [, $reader] = $this->createApiToken([ApiScope::EstimateRead], [ApiScope::EstimateRead]);
        [, $writer] = $this->createApiToken([ApiScope::EstimateWrite], [ApiScope::EstimateWrite]);

        self::assertSame(200, $this->api('GET', $this->path, $reader));
        $this->assertDetails($this->entries()[$this->foreignEstimate->getId()], self::OTHER_USER);

        self::assertSame(401, $this->api('GET', $this->path), 'ohne API-Token');
        self::assertSame(403, $this->api('GET', $this->path, $writer), 'Token ohne estimate:read');
    }

    private function estimate(Ride $ride, ?User $user, int $participants): RideEstimate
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

    /**
     * @return array<int, array<string, mixed>>
     */
    private function entries(): array
    {
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return array_column($data['estimates'], null, 'id');
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function assertNoDetails(array $entry): void
    {
        self::assertArrayNotHasKey('latitude', $entry);
        self::assertArrayNotHasKey('longitude', $entry);
        self::assertArrayNotHasKey('user', $entry);
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function assertDetails(array $entry, string $email): void
    {
        self::assertSame(self::LATITUDE, $entry['latitude']);
        self::assertSame(self::LONGITUDE, $entry['longitude']);
        self::assertSame($this->user($email)->getUsername(), $entry['user']);
    }
}
