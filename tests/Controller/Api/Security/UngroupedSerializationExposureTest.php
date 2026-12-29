<?php declare(strict_types=1);

namespace Tests\Controller\Api\Security;

use App\Entity\ApiToken;
use App\Entity\City;
use App\Entity\Ride;
use App\Entity\SocialNetworkProfile;
use App\Entity\Subride;
use App\Entity\Track;
use App\Entity\TrackPolyline;
use App\Entity\User;
use App\Enum\PolylineResolution;
use App\Repository\RideRepository;
use App\Security\ApiToken\ApiScope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\Controller\Api\AbstractApiControllerTestCase;

/**
 * F3 der Sicherheitspruefung vom 21.12.2026: Mehrere Endpunkte serialisierten
 * ohne Gruppen. Ueber Subride::$ride, Ride::$tracks und City::getCurrentRide()
 * gingen so geloeschte und gesperrte Tracks samt Polylinie und Benutzername
 * hinaus, dazu abgeschaltete Social-Media-Profile mit ihren Abruffehlern.
 *
 * Jede Methode laeuft in einer Transaktion, die am Ende zurueckgerollt wird.
 */
class UngroupedSerializationExposureTest extends AbstractApiControllerTestCase
{
    private const HIDDEN_USERNAME = 'f3-zurueckgezogen';
    private const HIDDEN_POLYLINE = 'f3_geheime_route_zur_haustuer';
    private const STRAVA_ACTIVITY_ID = '98765432123';
    private const VISIBLE_STRAVA_ACTIVITY_ID = '55556666777';
    private const USER_STRAVA_ID = 'strava-konto-f3-4711';
    private const USER_FACEBOOK_ID = 'facebook-konto-f3-4711';
    private const DISABLED_PROFILE = 'https://example.org/f3-abgeschaltet';
    private const FETCH_ERROR = 'f3-interner-abruffehler';
    private const ACTIVE_FEEDS_PROFILE_ID = 7_654_321;

    /** Nur fuer Dienst-Token und API-Tokens mit socialnetwork:read. */
    private const INTERNAL_KEYS = ['last_fetch_failure_error', 'last_fetch_failure_date_time', 'last_fetch_success_date_time', 'feeds_profile_id'];

    /** Felder, die nur die socialnetwork-profiles-Endpunkte ausgeben. */
    private const SERVICE_ONLY_KEYS = ['last_fetch_failure_error', 'last_fetch_failure_date_time', 'last_fetch_success_date_time', 'additional_data', 'feeds_profile_id'];

    private City $hamburg;
    private Ride $pastRide;
    private Ride $currentRide;
    private Subride $subride;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client->disableReboot();
        $this->entityManager->getConnection()->beginTransaction();

        $deletedTrack = $this->entityManager->getRepository(Track::class)->findOneBy(['deleted' => true]);
        self::assertInstanceOf(Track::class, $deletedTrack, 'Fixtures must include a deleted track');

        $this->pastRide = $deletedTrack->getRide();
        $this->hamburg = $this->pastRide->getCity();

        /** @var RideRepository $rideRepository */
        $rideRepository = $this->entityManager->getRepository(Ride::class);
        $currentRide = $rideRepository->findCurrentRideForCity($this->hamburg);
        self::assertInstanceOf(Ride::class, $currentRide, 'Fixtures must include a current ride for Hamburg');
        $this->currentRide = $currentRide;

        $owner = $this->entityManager->getRepository(User::class)->findOneBy(['username' => 'cyclist']);
        self::assertInstanceOf(User::class, $owner);
        $owner->setStravaId(self::USER_STRAVA_ID)->setFacebookId(self::USER_FACEBOOK_ID);

        $hiddenOwner = (new User())->setUsername(self::HIDDEN_USERNAME)->setEmail('f3-zurueckgezogen@example.org');
        $this->entityManager->persist($hiddenOwner);

        foreach ([$this->pastRide, $this->currentRide] as $ride) {
            $this->addTrack($ride, $hiddenOwner, enabled: true, deleted: true);
            $this->addTrack($ride, $hiddenOwner, enabled: false, deleted: false);
            $this->addTrack($ride, $owner, enabled: true, deleted: false, polyline: '_p~iF~ps|U_ulLnnqC', stravaActivityId: (int) self::VISIBLE_STRAVA_ACTIVITY_ID);
        }

        $cityProfile = (new SocialNetworkProfile())
            ->setCity($this->hamburg)
            ->setNetwork('homepage')
            ->setIdentifier(self::DISABLED_PROFILE)
            ->setEnabled(false)
            ->setLastFetchFailureError(self::FETCH_ERROR)
            ->setFeedsProfileId(987654)
            ->setAdditionalData(['intern' => self::FETCH_ERROR]);
        $rideProfile = (new SocialNetworkProfile())
            ->setRide($this->pastRide)
            ->setNetwork('homepage')
            ->setIdentifier(self::DISABLED_PROFILE)
            ->setEnabled(false);
        $this->hamburg->addSocialNetworkProfile($cityProfile);
        $this->pastRide->addSocialNetworkProfile($rideProfile);
        $this->entityManager->persist($cityProfile);
        $this->entityManager->persist($rideProfile);

        // Auch ein aktives Profil darf seinen Abruffehler nur den Diensten zeigen.
        foreach ($this->hamburg->getSocialNetworkProfiles() as $profile) {
            if ($profile->isEnabled()) {
                $profile->setLastFetchFailureError(self::FETCH_ERROR)->setFeedsProfileId(self::ACTIVE_FEEDS_PROFILE_ID);
            }
        }

        $this->subride = (new Subride())
            ->setRide($this->pastRide)
            ->setUser($owner)
            ->setTitle('F3 Zubringer')
            ->setLocation('Rathausmarkt')
            ->setDateTime(new \DateTime('2026-09-01 18:30:00'));
        $this->entityManager->persist($this->subride);

        $this->entityManager->flush();
    }

    protected function tearDown(): void
    {
        $connection = $this->entityManager->getConnection();

        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        }

        parent::tearDown();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function publicEndpointProvider(): array
    {
        return [
            'city detail' => ['/api/{city}'],
            'current ride' => ['/api/{city}/current'],
            'past ride' => ['/api/{city}/{past}'],
            'current ride by date' => ['/api/{city}/{current}'],
            'subride list' => ['/api/{city}/{past}/subride'],
            'subride detail' => ['/api/{city}/{past}/{subride}'],
            'cycles' => ['/api/cycles'],
            'cycles of city by query' => ['/api/cycles?citySlug={city}'],
            'cycles of city' => ['/api/{city}/cycles'],
            'locations' => ['/api/{city}/location'],
            'ride list extended' => ['/api/ride?citySlug={city}&extended=true&size=100'],
            'city list extended' => ['/api/city?extended=true&size=100'],
            'ride tracks' => ['/api/{city}/{past}/listTracks'],
            'track list' => ['/api/track?citySlug={city}&size=100'],
            'ride photos' => ['/api/{city}/{past}/listPhotos'],
            'photo list' => ['/api/photo'],
            'post list' => ['/api/post'],
            'weather list' => ['/api/{city}/{past}/weather'],
        ];
    }

    #[DataProvider('publicEndpointProvider')]
    #[TestDox('GET $endpoint shows no hidden track, Strava ID, disabled profile or fetch error')]
    public function testPublicEndpointExposesNothingHidden(string $endpoint): void
    {
        $this->client->request('GET', $this->resolve($endpoint));

        $this->assertResponseIsSuccessful();
        $this->assertNothingHidden((string) $this->client->getResponse()->getContent(), serviceEndpoint: false);
    }

    #[TestDox('The ride detail lists only visible tracks, posts and profiles')]
    public function testRideDetailCountsOnlyVisibleRelations(): void
    {
        $this->client->request('GET', $this->resolve('/api/{city}/{past}'));
        $this->assertResponseIsSuccessful();

        $data = json_decode((string) $this->client->getResponse()->getContent(), true);

        $visibleTracks = $this->pastRide->getTracks()->filter(fn (Track $track): bool => $track->getEnabled() && !$track->getDeleted())->count();
        $visiblePosts = $this->pastRide->getPosts()->filter(fn ($post): bool => $post->getEnabled())->count();

        self::assertGreaterThan($visibleTracks, $this->pastRide->getTracks()->count(), 'Scenario needs hidden tracks');
        self::assertCount($visibleTracks, $data['tracks']);
        self::assertCount($visiblePosts, $data['posts'] ?? []);
        self::assertNotContains(self::DISABLED_PROFILE, array_column($data['social_network_profiles'] ?? [], 'identifier'));
    }

    #[TestDox('The city detail keeps its public fields')]
    public function testCityDetailKeepsPublicFields(): void
    {
        $this->client->request('GET', $this->resolve('/api/{city}'));
        $this->assertResponseIsSuccessful();

        $data = json_decode((string) $this->client->getResponse()->getContent(), true);

        foreach (['id', 'slug', 'name', 'title', 'main_slug', 'slugs', 'latitude', 'longitude', 'timezone', 'color', 'social_network_profiles'] as $key) {
            self::assertArrayHasKey($key, $data);
        }

        self::assertArrayNotHasKey('current_ride', $data);
        self::assertNotEmpty($data['social_network_profiles']);
        self::assertNotContains(self::DISABLED_PROFILE, array_column($data['social_network_profiles'], 'identifier'));
    }

    /**
     * Der ride-generator liest /api/cycles?validNow=true&citySlug=… in sein
     * Model CityCycle (samt City und CitySlug) ein.
     */
    #[TestDox('/api/cycles keeps every field the ride-generator reads')]
    public function testCyclesKeepRideGeneratorFields(): void
    {
        $this->client->request('GET', $this->resolve('/api/cycles?citySlug={city}'));
        $this->assertResponseIsSuccessful();

        $cycles = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertNotEmpty($cycles);

        foreach ($cycles as $cycle) {
            foreach (['id', 'city', 'day_of_week', 'created_at'] as $key) {
                self::assertArrayHasKey($key, $cycle);
            }

            foreach (['id', 'name', 'title', 'slugs', 'timezone'] as $key) {
                self::assertArrayHasKey($key, $cycle['city']);
            }

            self::assertArrayHasKey('slug', $cycle['city']['slugs'][0]);
            self::assertArrayNotHasKey('current_ride', $cycle['city']);
            self::assertArrayNotHasKey('social_network_profiles', $cycle['city']);
        }
    }

    /**
     * feeds liest id, network, identifier, auto_fetch und additional_data,
     * activity die identifier. Das muss ohne Token weiter gehen, abgeschaltete
     * Profile und Abrufstatus/Feeds-ID gehen an anonyme Leser aber nicht hinaus.
     */
    #[TestDox('The social network profile endpoints keep the fields feeds and activity read, without internal fields for anonymous readers')]
    public function testSocialNetworkProfileEndpointsKeepServiceFields(): void
    {
        $this->client->request('GET', $this->resolve('/api/{city}/socialnetwork-profiles'));
        $this->assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();
        $this->assertNothingHidden($content, serviceEndpoint: true);
        $this->assertNoInternalProfileFields($content);

        $profiles = json_decode($content, true);
        self::assertNotEmpty($profiles);
        foreach (['id', 'identifier', 'network', 'auto_fetch', 'city_id'] as $key) {
            self::assertArrayHasKey($key, $profiles[0]);
        }
        self::assertArrayNotHasKey('city', $profiles[0]);
        self::assertArrayNotHasKey('user', $profiles[0]);

        $this->client->request('GET', '/api/socialnetwork-profiles?size=1000');
        $this->assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();
        $this->assertNothingHidden($content, serviceEndpoint: true);
        $this->assertNoInternalProfileFields($content);
        self::assertArrayHasKey('additional_data', array_merge(...json_decode($content, true)['data']));
    }

    #[TestDox('Own services see fetch status and feeds id of active profiles')]
    public function testOwnServiceSeesInternalProfileFields(): void
    {
        $this->actAsOwnService();

        $this->assertInternalProfileFieldsVisible();
    }

    #[TestDox('An API token with socialnetwork:read sees fetch status and feeds id of active profiles')]
    public function testApiTokenWithScopeSeesInternalProfileFields(): void
    {
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer ' . $this->createApiToken([ApiScope::SocialNetworkRead]));

        $this->assertInternalProfileFieldsVisible();
    }

    #[TestDox('An API token without socialnetwork:read does not see internal profile fields')]
    public function testApiTokenWithoutScopeSeesNoInternalProfileFields(): void
    {
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer ' . $this->createApiToken([ApiScope::PhotoRead]));

        $this->client->request('GET', $this->resolve('/api/{city}/socialnetwork-profiles'));
        $this->assertResponseIsSuccessful();
        $this->assertNoInternalProfileFields((string) $this->client->getResponse()->getContent());
    }

    #[TestDox('A wrong service token does not see internal profile fields')]
    public function testWrongServiceTokenSeesNoInternalProfileFields(): void
    {
        $this->actAsOwnService('falsches-token');

        $this->client->request('GET', '/api/socialnetwork-profiles?size=1000');
        $this->assertResponseIsSuccessful();
        $this->assertNoInternalProfileFields((string) $this->client->getResponse()->getContent());
    }

    private function assertInternalProfileFieldsVisible(): void
    {
        foreach ([$this->resolve('/api/{city}/socialnetwork-profiles'), '/api/socialnetwork-profiles?size=1000'] as $endpoint) {
            $this->client->request('GET', $endpoint);
            $this->assertResponseIsSuccessful();
            $content = (string) $this->client->getResponse()->getContent();
            $this->assertNothingHidden($content, serviceEndpoint: true);
            self::assertStringNotContainsString(self::DISABLED_PROFILE, $content, 'disabled profile leaked: ' . $endpoint);

            $data = json_decode($content, true);
            $profiles = $data['data'] ?? $data;
            self::assertContains(self::FETCH_ERROR, array_column($profiles, 'last_fetch_failure_error'), $endpoint);
            self::assertContains(self::ACTIVE_FEEDS_PROFILE_ID, array_column($profiles, 'feeds_profile_id'), $endpoint);
        }
    }

    private function assertNoInternalProfileFields(string $content): void
    {
        self::assertStringNotContainsString(self::DISABLED_PROFILE, $content, 'disabled profile leaked: ' . $this->client->getRequest()->getUri());
        self::assertStringNotContainsString(self::FETCH_ERROR, $content, 'fetch error leaked: ' . $this->client->getRequest()->getUri());

        foreach (self::INTERNAL_KEYS as $key) {
            self::assertStringNotContainsString(sprintf('"%s"', $key), $content, sprintf('"%s" leaked: %s', $key, $this->client->getRequest()->getUri()));
        }
    }

    /**
     * @param list<ApiScope> $scopes
     */
    private function createApiToken(array $scopes): string
    {
        $userRepository = $this->entityManager->getRepository(User::class);
        $owner = $userRepository->findOneBy(['email' => 'testuser@criticalmass.in']);
        $admin = $userRepository->findOneBy(['email' => 'admin@criticalmass.in']);
        self::assertInstanceOf(User::class, $owner);
        self::assertInstanceOf(User::class, $admin);

        $apiToken = (new ApiToken($owner))
            ->setName('F3-Test')
            ->setPurpose('Profile lesen')
            ->setRequestedScopes($scopes);
        $plainToken = $apiToken->generate();
        $apiToken->decide($scopes, $admin);

        $this->entityManager->persist($apiToken);
        $this->entityManager->flush();

        return $plainToken;
    }

    #[TestDox('PUT weather answers with the ride but without hidden tracks')]
    public function testWeatherWriteAnswerExposesNothingHidden(): void
    {
        $this->actAsOwnService();

        $this->client->request('PUT', $this->resolve('/api/{city}/{past}/weather'), [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'temperature_min' => 10.0,
            'temperature_max' => 20.0,
            'weather' => 'Clear',
        ]));

        self::assertSame(201, $this->client->getResponse()->getStatusCode());
        $this->assertNothingHidden((string) $this->client->getResponse()->getContent(), serviceEndpoint: false);
    }

    #[TestDox('POST estimate answers with the estimate only')]
    public function testEstimateAnswerExposesNothingHidden(): void
    {
        $this->actAsOwnService();

        $this->client->request('POST', '/api/estimate', [
            'citySlug' => $this->hamburg->getMainSlugString(),
            'rideIdentifier' => $this->pastRide->getDateTime()->format('Y-m-d'),
        ], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['estimation' => 321]));

        $this->assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();
        $this->assertNothingHidden($content, serviceEndpoint: false);

        $data = json_decode($content, true);
        self::assertSame(321, $data['estimated_participants']);
        self::assertArrayNotHasKey('ride', $data);
        self::assertArrayNotHasKey('track', $data);
        self::assertArrayNotHasKey('user', $data);
    }

    private function assertNothingHidden(string $content, bool $serviceEndpoint): void
    {
        foreach ([self::HIDDEN_USERNAME, self::HIDDEN_POLYLINE, self::STRAVA_ACTIVITY_ID, self::VISIBLE_STRAVA_ACTIVITY_ID, self::USER_STRAVA_ID, self::USER_FACEBOOK_ID, 'strava_activity_id', 'strava_id', 'facebook_id', '@criticalmass.in'] as $secret) {
            self::assertStringNotContainsString($secret, $content, sprintf('"%s" leaked: %s', $secret, $this->client->getRequest()->getUri()));
        }

        if ($serviceEndpoint) {
            return;
        }

        self::assertStringNotContainsString(self::DISABLED_PROFILE, $content, 'disabled profile leaked: ' . $this->client->getRequest()->getUri());
        self::assertStringNotContainsString(self::FETCH_ERROR, $content, 'fetch error leaked: ' . $this->client->getRequest()->getUri());

        foreach (self::SERVICE_ONLY_KEYS as $key) {
            self::assertStringNotContainsString(sprintf('"%s"', $key), $content, sprintf('"%s" leaked: %s', $key, $this->client->getRequest()->getUri()));
        }
    }

    private function resolve(string $endpoint): string
    {
        return strtr($endpoint, [
            '{city}' => $this->hamburg->getMainSlugString(),
            '{past}' => $this->pastRide->getDateTime()->format('Y-m-d'),
            '{current}' => $this->currentRide->getDateTime()->format('Y-m-d'),
            '{subride}' => (string) $this->subride->getId(),
        ]);
    }

    private function addTrack(Ride $ride, User $owner, bool $enabled, bool $deleted, string $polyline = self::HIDDEN_POLYLINE, int $stravaActivityId = 98765432123): void
    {
        $track = new Track();
        $track->setRide($ride)->setUser($owner);
        $track->setSource(Track::TRACK_SOURCE_STRAVA);
        $track->setStravaActivityId($stravaActivityId);
        $track->setDistance(12.3);
        $track->setPoints(10);
        $track->setStartDateTime(clone $ride->getDateTime());
        $track->setEndDateTime((clone $ride->getDateTime())->modify('+2 hours'));
        $track->setCreationDateTime(new \DateTime());
        $track->setEnabled($enabled);
        $track->setDeleted($deleted);
        $track->setReviewed(true);

        foreach (PolylineResolution::cases() as $resolution) {
            $track->addTrackPolyline((new TrackPolyline())->setResolution($resolution)->setPolyline($polyline)->setNumPoints(10));
        }

        $ride->addTrack($track);
        $this->entityManager->persist($track);
    }
}
