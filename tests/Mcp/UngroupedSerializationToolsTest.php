<?php declare(strict_types=1);

namespace Tests\Mcp;

use App\Entity\City;
use App\Entity\Ride;
use App\Entity\SocialNetworkProfile;
use App\Entity\Track;
use App\Entity\TrackPolyline;
use App\Entity\User;
use App\Enum\PolylineResolution;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * F3 der Sicherheitspruefung vom 21.12.2026: list_subrides, list_city_cycles,
 * list_locations und Co. serialisierten ohne Gruppen. Ueber Subride::$ride,
 * Ride::$tracks und City::getCurrentRide() gingen geloeschte und gesperrte
 * Tracks samt Polylinie, Benutzername und Strava-Aktivitaet hinaus.
 */
final class UngroupedSerializationToolsTest extends AbstractMcpTestCase
{
    private const HIDDEN_USERNAME = 'f3-mcp-zurueckgezogen';
    private const HIDDEN_POLYLINE = 'f3_mcp_geheime_route';
    private const STRAVA_ACTIVITY_ID = 98765432199;
    private const DISABLED_PROFILE = 'https://example.org/f3-mcp-abgeschaltet';
    private const FETCH_ERROR = 'f3-mcp-abruffehler';

    private City $city;

    /**
     * @return array<string, array{string, string, array<string, mixed>}>
     */
    public static function readToolProvider(): array
    {
        return [
            'get_city' => ['get_city', 'city:read', []],
            'list_cities extended' => ['list_cities', 'city:read', ['extended' => true, 'size' => 1000]],
            'list_city_cycles' => ['list_city_cycles', 'city:read', []],
            'list_locations' => ['list_locations', 'city:read', []],
            'get_location' => ['get_location', 'city:read', ['locationSlug' => 'f3-treffpunkt']],
            'get_ride' => ['get_ride', 'ride:read', ['rideIdentifier' => '{past}']],
            'get_current_ride' => ['get_current_ride', 'ride:read', []],
            'list_subrides' => ['list_subrides', 'ride:read', ['rideIdentifier' => '{past}']],
            'list_rides extended' => ['list_rides', 'ride:read', ['extended' => true]],
            'list_ride_tracks' => ['list_ride_tracks', 'track:read', ['rideIdentifier' => '{past}']],
            'list_tracks' => ['list_tracks', 'track:read', []],
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('readToolProvider')]
    public function testReadToolExposesNothingHidden(string $tool, string $scope, array $arguments): void
    {
        $past = $this->createScenario();
        $token = $this->obtainAccessToken($scope);

        $arguments = array_map(static fn (mixed $value): mixed => '{past}' === $value ? $past : $value, $arguments);
        $arguments['citySlug'] = $this->city->getMainSlugString();

        $result = $this->callTool($token, $tool, $arguments);

        self::assertFalse($result['isError'], $result['text']);

        foreach ([self::HIDDEN_USERNAME, self::HIDDEN_POLYLINE, (string) self::STRAVA_ACTIVITY_ID, self::DISABLED_PROFILE, self::FETCH_ERROR, 'strava_activity_id', 'email', 'feeds_profile_id', 'additional_data'] as $secret) {
            self::assertStringNotContainsString($secret, $result['text'], sprintf('%s leaked "%s"', $tool, $secret));
        }
    }

    public function testCityCyclesKeepRideGeneratorFields(): void
    {
        $this->createScenario();
        $token = $this->obtainAccessToken('city:read');

        $result = $this->callTool($token, 'list_city_cycles', ['citySlug' => $this->city->getMainSlugString()]);

        self::assertFalse($result['isError'], $result['text']);
        self::assertCount(1, $result['json']);
        self::assertSame(5, $result['json'][0]['day_of_week']);
        self::assertSame($this->city->getMainSlugString(), $result['json'][0]['city']['slugs'][0]['slug']);
    }

    /**
     * Legt eine Stadt mit vergangener und kommender Tour an. Beide tragen
     * einen sichtbaren, einen geloeschten und einen gesperrten Track.
     *
     * @return string die Kennung der vergangenen Tour
     */
    private function createScenario(): string
    {
        $this->city = $this->createCity('F3-Stadt');

        $past = $this->createRide($this->city, '2026-09-01 19:00:00');
        $current = $this->createRide($this->city, (new \DateTime('+7 days'))->format('Y-m-d 19:00:00'));

        $hiddenOwner = (new User())->setUsername(self::HIDDEN_USERNAME)->setEmail('f3-mcp@example.org');
        $this->em()->persist($hiddenOwner);

        foreach ([$past, $current] as $ride) {
            $this->city->addRide($ride);
            $this->addTrack($ride, true, false, $this->user, 'f3_mcp_sichtbare_route');
            $this->addTrack($ride, true, true, $hiddenOwner);
            $this->addTrack($ride, false, false, $hiddenOwner);
        }

        $cityProfile = $this->createSocialProfile($this->city, self::DISABLED_PROFILE);
        $cityProfile->setEnabled(false)->setLastFetchFailureError(self::FETCH_ERROR)->setFeedsProfileId(4711)->setAdditionalData(['x' => 1]);
        $this->city->addSocialNetworkProfile($cityProfile);

        $activeProfile = $this->createSocialProfile($this->city, 'https://example.org/f3-mcp-aktiv');
        $activeProfile->setLastFetchFailureError(self::FETCH_ERROR)->setFeedsProfileId(4712);
        $this->city->addSocialNetworkProfile($activeProfile);

        $rideProfile = (new SocialNetworkProfile())->setRide($past)->setNetwork('homepage')->setIdentifier(self::DISABLED_PROFILE)->setEnabled(false);
        $past->addSocialNetworkProfile($rideProfile);
        $this->em()->persist($rideProfile);

        $subride = $this->createSubride($past);
        $subride->setUser($this->user);
        $past->addSubride($subride);

        $this->city->addCycle($this->createCityCycle($this->city));
        $this->createLocation($this->city, 'f3-treffpunkt');

        $this->em()->flush();

        return $past->getDateTime()->format('Y-m-d');
    }

    private function addTrack(Ride $ride, bool $enabled, bool $deleted, User $owner, string $polyline = self::HIDDEN_POLYLINE): void
    {
        $track = $this->createTrack($ride);
        $track
            ->setUser($owner)
            ->setEnabled($enabled)
            ->setDeleted($deleted)
            ->setSource(Track::TRACK_SOURCE_STRAVA)
            ->setStravaActivityId(self::STRAVA_ACTIVITY_ID)
            ->setStartDateTime(clone $ride->getDateTime())
            ->setEndDateTime((clone $ride->getDateTime())->modify('+2 hours'));

        foreach (PolylineResolution::cases() as $resolution) {
            $track->addTrackPolyline((new TrackPolyline())->setResolution($resolution)->setPolyline($polyline)->setNumPoints(10));
        }

        $ride->addTrack($track);
    }
}
