<?php declare(strict_types=1);

namespace Tests\Mcp;

use App\Criticalmass\SocialNetwork\FeedsApi\Dto\Profile;
use App\Criticalmass\SocialNetwork\FeedsApi\FeedsApiClientInterface;
use App\Criticalmass\SocialNetwork\NetworkManager\NetworkManagerInterface;
use App\Criticalmass\TextParser\TextLength;
use App\Entity\CityActivity;
use App\Entity\CityCycle;
use App\Entity\Ride;
use App\Entity\RideEstimate;
use App\Entity\SocialNetworkProfile;
use App\Entity\Weather;
use App\Repository\ParticipationRepository;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Integrationstests der schreibenden Tools: führen das Tool über /mcp aus und
 * prüfen den persistierten Zustand. Assertions sind auf die im Test (in einer
 * zurückgerollten Transaktion) angelegten Entities gescopt, damit CI-Fixtures
 * nicht stören; Städte nutzen eindeutige Slugs.
 */
final class WriteToolsTest extends AbstractMcpTestCase
{
    protected function userRoles(): array
    {
        return ['ROLE_ADMIN'];
    }

    private function uniqueSlug(): string
    {
        return 'mcp-new-' . substr(md5(uniqid('', true)), 0, 10);
    }

    public function testCreateCityPersistsCity(): void
    {
        // Die Slugs werden aus dem Namen abgeleitet (CitySlugHandler), daher über
        // einen eindeutigen Namen verifizieren.
        $name = 'Teststadt ' . substr(md5(uniqid('', true)), 0, 8);
        $token = $this->obtainAccessToken('city:write');

        $result = $this->callTool($token, 'create_city', [
            'citySlug' => $this->uniqueSlug(),
            'region' => 'bayern',
            'city' => ['city' => $name, 'timezone' => 'Europe/Berlin'],
        ]);

        self::assertFalse($result['isError'], $result['text']);

        $cities = $this->em()->getRepository(\App\Entity\City::class)->findBy(['city' => $name]);
        self::assertCount(1, $cities);
        self::assertSame('bayern', $cities[0]->getRegion()?->getSlug());
        self::assertSame($this->user->getId(), $cities[0]->getUser()?->getId());
    }

    public function testCreateCityRejectsATakenGeneratedSlug(): void
    {
        $name = 'Mcpstadt' . substr(md5(uniqid('', true)), 0, 8);
        $this->createCity($name, strtolower($name));
        $token = $this->obtainAccessToken('city:write');

        $result = $this->callTool($token, 'create_city', [
            'citySlug' => $this->uniqueSlug(),
            'region' => 'bayern',
            'city' => ['city' => $name, 'timezone' => 'Europe/Berlin'],
        ]);

        self::assertTrue($result['isError']);
        self::assertStringContainsString('existiert bereits', $result['text']);
        self::assertCount(1, $this->em()->getRepository(\App\Entity\City::class)->findBy(['city' => $name]));
    }

    public function testCreateCityNeedsARegion(): void
    {
        $token = $this->obtainAccessToken('city:write');

        $result = $this->callTool($token, 'create_city', [
            'citySlug' => $this->uniqueSlug(),
            'region' => 'germany',
            'city' => ['city' => 'Ohne Region'],
        ]);

        self::assertTrue($result['isError']);
        self::assertStringContainsString('region', $result['text']);
    }

    public function testCreateCityRejectsDuplicateSlug(): void
    {
        $city = $this->createCity();
        $token = $this->obtainAccessToken('city:write');

        $result = $this->callTool($token, 'create_city', [
            'citySlug' => $city->getMainSlugString(),
            'city' => ['city' => 'Hamburg'],
        ]);

        self::assertTrue($result['isError']);
        self::assertStringContainsString('existiert bereits', $result['text']);
    }

    public function testUpdateCityChangesTitle(): void
    {
        $city = $this->createCity('Alt-Stadt');
        $token = $this->obtainAccessToken('city:write');

        $result = $this->callTool($token, 'update_city', [
            'citySlug' => $city->getMainSlugString(),
            'city' => ['title' => 'Neuer Titel'],
        ]);

        self::assertFalse($result['isError'], $result['text']);

        $cityId = $city->getId();
        $this->em()->clear();
        $updated = $this->em()->getRepository(\App\Entity\City::class)->find($cityId);
        self::assertSame('Neuer Titel', $updated?->getTitle());
    }

    public function testSetCityEnabledDisablesCity(): void
    {
        $city = $this->createCity();
        $token = $this->obtainAccessToken('city:write');

        $result = $this->callTool($token, 'set_city_enabled', [
            'citySlug' => $city->getMainSlugString(),
            'enabled' => false,
        ]);

        self::assertFalse($result['isError'], $result['text']);
        self::assertFalse($result['json']['enabled']);

        $cityId = $city->getId();
        $this->em()->clear();
        $reloaded = $this->em()->getRepository(\App\Entity\City::class)->find($cityId);
        self::assertFalse($reloaded?->isEnabled());
    }

    public function testSetCityEnabledRejectsNonBoolean(): void
    {
        $city = $this->createCity();
        $token = $this->obtainAccessToken('city:write');

        $result = $this->callTool($token, 'set_city_enabled', [
            'citySlug' => $city->getMainSlugString(),
            'enabled' => 'nein',
        ]);

        self::assertTrue($result['isError']);
        self::assertStringContainsString('Boolean', $result['text']);
    }

    public function testCreateRidePersistsRide(): void
    {
        $city = $this->createCity();
        $title = 'Oktober-Tour-' . uniqid();
        $token = $this->obtainAccessToken('ride:write');

        $result = $this->callTool($token, 'create_ride', [
            'citySlug' => $city->getMainSlugString(),
            'rideIdentifier' => '2026-10-10',
            'ride' => ['title' => $title],
        ]);

        self::assertFalse($result['isError'], $result['text']);
        self::assertCount(1, $this->em()->getRepository(Ride::class)->findBy(['title' => $title]));
    }

    public function testUpdateRideChangesTitle(): void
    {
        $city = $this->createCity();
        $ride = $this->createRide($city, '2026-09-01 19:00:00', 'Alt');
        $token = $this->obtainAccessToken('ride:write');

        $result = $this->callTool($token, 'update_ride', [
            'citySlug' => $city->getMainSlugString(),
            'rideIdentifier' => '2026-09-01',
            'ride' => ['title' => 'Neu'],
        ]);

        self::assertFalse($result['isError'], $result['text']);

        $rideId = $ride->getId();
        $this->em()->clear();
        $updated = $this->em()->getRepository(Ride::class)->find($rideId);
        self::assertSame('Neu', $updated?->getTitle());
        self::assertSame($this->user->getId(), $updated->getUser()?->getId());
        self::assertNotNull($updated->getUpdatedAt());
    }

    /**
     * F12: Ein Wert ueber dem smallint endete als Datenbankfehler; das Werkzeug
     * muss ihn als Fehler melden, ohne zu schreiben.
     */
    public function testUpdateRideRejectsEstimatedParticipantsBeyondSmallint(): void
    {
        $city = $this->createCity();
        $ride = $this->createRide($city, '2026-09-01 19:00:00', 'Alt');
        $token = $this->obtainAccessToken('ride:write');

        $result = $this->callTool($token, 'update_ride', [
            'citySlug' => $city->getMainSlugString(),
            'rideIdentifier' => '2026-09-01',
            'ride' => ['estimated_participants' => 40000],
        ]);

        self::assertTrue($result['isError'], $result['text']);

        $rideId = $ride->getId();
        $this->em()->clear();
        self::assertNull($this->em()->getRepository(Ride::class)->find($rideId)?->getEstimatedParticipants());
    }

    public function testSetRideEnabledDisablesRide(): void
    {
        $city = $this->createCity();
        $ride = $this->createRide($city, '2026-09-01 19:00:00');
        $token = $this->obtainAccessToken('ride:write');

        $result = $this->callTool($token, 'set_ride_enabled', [
            'citySlug' => $city->getMainSlugString(),
            'rideIdentifier' => '2026-09-01',
            'enabled' => false,
        ]);

        self::assertFalse($result['isError'], $result['text']);
        self::assertFalse($result['json']['enabled']);

        $rideId = $ride->getId();
        $this->em()->clear();
        $reloaded = $this->em()->getRepository(Ride::class)->find($rideId);
        self::assertFalse($reloaded?->isEnabled());
    }

    public function testDeleteCycleRejectsForeignCity(): void
    {
        $city = $this->createCity();
        $otherCity = $this->createCity('Andere-Stadt');
        $cycle = $this->createCityCycle($otherCity);
        $token = $this->obtainAccessToken('cycle:write');

        $result = $this->callTool($token, 'delete_cycle', [
            'citySlug' => $city->getMainSlugString(),
            'cycleId' => $cycle->getId(),
        ]);

        self::assertTrue($result['isError']);
    }

    public function testSetParticipationPersistsForTokenUser(): void
    {
        $city = $this->createCity();
        $date = (new \DateTimeImmutable('+7 days'))->format('Y-m-d');
        $ride = $this->createRide($city, $date . ' 19:00:00');
        $token = $this->obtainAccessToken('participation:write');

        $result = $this->callTool($token, 'set_participation', [
            'citySlug' => $city->getMainSlugString(),
            'rideIdentifier' => $date,
            'status' => 'yes',
        ]);

        self::assertFalse($result['isError'], $result['text']);

        $participation = $this->client->getContainer()->get(ParticipationRepository::class)
            ->findParticipationForUserAndRide($this->user, $ride);
        self::assertNotNull($participation);
    }

    public function testSetParticipationRejectsConfirmationForDisabledRide(): void
    {
        $city = $this->createCity();
        $date = (new \DateTimeImmutable('+7 days'))->format('Y-m-d');
        $ride = $this->createRide($city, $date . ' 19:00:00');
        $ride->setEnabled(false);
        $this->em()->flush();
        $token = $this->obtainAccessToken('participation:write');

        $arguments = ['citySlug' => $city->getMainSlugString(), 'rideIdentifier' => $date];

        self::assertTrue($this->callTool($token, 'set_participation', $arguments + ['status' => 'yes'])['isError']);
        self::assertFalse($this->callTool($token, 'set_participation', $arguments + ['status' => 'no'])['isError']);
    }

    public function testSetParticipationRejectsConfirmationForOldRide(): void
    {
        $city = $this->createCity();
        $this->createRide($city, '2025-09-05 19:00:00');
        $token = $this->obtainAccessToken('participation:write');

        $arguments = ['citySlug' => $city->getMainSlugString(), 'rideIdentifier' => '2025-09-05'];

        self::assertTrue($this->callTool($token, 'set_participation', $arguments + ['status' => 'yes'])['isError']);
        self::assertFalse($this->callTool($token, 'set_participation', $arguments + ['status' => 'no'])['isError']);
    }

    public function testSetParticipationRejectsInvalidStatus(): void
    {
        $city = $this->createCity();
        $date = (new \DateTimeImmutable('+7 days'))->format('Y-m-d');
        $this->createRide($city, $date . ' 19:00:00');
        $token = $this->obtainAccessToken('participation:write');

        $result = $this->callTool($token, 'set_participation', [
            'citySlug' => $city->getMainSlugString(),
            'rideIdentifier' => $date,
            'status' => 'vielleicht-nicht',
        ]);

        self::assertTrue($result['isError']);
    }

    public function testCreateRideEstimatePersists(): void
    {
        $city = $this->createCity();
        $ride = $this->createRide($city, '2026-09-01 19:00:00');
        $token = $this->obtainAccessToken('estimate:write');

        $result = $this->callTool($token, 'create_ride_estimate', [
            'citySlug' => $city->getMainSlugString(),
            'rideIdentifier' => '2026-09-01',
            'estimation' => 250,
        ]);

        self::assertFalse($result['isError'], $result['text']);
        self::assertCount(1, $this->em()->getRepository(RideEstimate::class)->findBy(['ride' => $ride]));
    }

    public function testListRideEstimatesReturnsIds(): void
    {
        $city = $this->createCity();
        $ride = $this->createRide($city, '2026-09-01 19:00:00');
        $estimate = $this->createRideEstimate($ride, 123);
        $token = $this->obtainAccessToken('estimate:read');

        $result = $this->callTool($token, 'list_ride_estimates', [
            'citySlug' => $city->getMainSlugString(),
            'rideIdentifier' => '2026-09-01',
        ]);

        self::assertFalse($result['isError'], $result['text']);
        $ids = array_column($result['json']['estimates'], 'id');
        self::assertContains($estimate->getId(), $ids);
    }

    public function testListRideEstimatesNeedsItsOwnScope(): void
    {
        $result = $this->callTool($this->obtainAccessToken('ride:read estimate:write'), 'list_ride_estimates', [
            'citySlug' => 'hamburg',
            'rideIdentifier' => '2026-09-01',
        ]);

        self::assertTrue($result['isError']);
        self::assertSame('Fehlender Scope: estimate:read', $result['text']);
    }

    public function testUpdateRideEstimateChangesEstimation(): void
    {
        $city = $this->createCity();
        $ride = $this->createRide($city, '2026-09-01 19:00:00');
        $estimate = $this->createRideEstimate($ride, 100);
        $token = $this->obtainAccessToken('estimate:write');

        $result = $this->callTool($token, 'update_ride_estimate', [
            'estimateId' => $estimate->getId(),
            'estimation' => 555,
        ]);

        self::assertFalse($result['isError'], $result['text']);

        $estimateId = $estimate->getId();
        $this->em()->clear();
        $updated = $this->em()->getRepository(RideEstimate::class)->find($estimateId);
        self::assertSame(555, $updated?->getEstimatedParticipants());
    }

    public function testUpdateRideEstimateRejectsUnknownId(): void
    {
        $token = $this->obtainAccessToken('estimate:write');

        $result = $this->callTool($token, 'update_ride_estimate', [
            'estimateId' => 999999999,
            'estimation' => 10,
        ]);

        self::assertTrue($result['isError']);
        self::assertStringContainsString('ID', $result['text']);
    }

    public function testSetWeatherPersists(): void
    {
        $city = $this->createCity();
        $ride = $this->createRide($city, '2026-09-01 19:00:00');
        $token = $this->obtainAccessToken('weather:write');

        $result = $this->callTool($token, 'set_weather', [
            'citySlug' => $city->getMainSlugString(),
            'rideIdentifier' => '2026-09-01',
            'weather' => ['temperatureMax' => 21.5, 'temperatureMin' => 12.0],
        ]);

        self::assertFalse($result['isError'], $result['text']);
        self::assertCount(1, $this->em()->getRepository(Weather::class)->findBy(['ride' => $ride]));
    }

    public function testCreateCyclePersists(): void
    {
        $city = $this->createCity();
        $token = $this->obtainAccessToken('cycle:write');

        $result = $this->callTool($token, 'create_cycle', [
            'citySlug' => $city->getMainSlugString(),
            'cycle' => ['dayOfWeek' => 5, 'weekOfMonth' => 0],
        ]);

        self::assertFalse($result['isError'], $result['text']);
        self::assertCount(1, $this->em()->getRepository(CityCycle::class)->findBy(['city' => $city]));
    }

    public function testCreateLocationPersists(): void
    {
        $city = $this->createCity();
        $token = $this->obtainAccessToken('location:write');

        $result = $this->callTool($token, 'create_location', [
            'citySlug' => $city->getMainSlugString(),
            'location' => ['title' => 'Rathausmarkt', 'latitude' => 53.55, 'longitude' => 9.99],
        ]);

        self::assertFalse($result['isError'], $result['text']);
        self::assertCount(1, $this->em()->getRepository(\App\Entity\Location::class)->findBy(['city' => $city]));
    }

    public function testUpdateLocationChangesTitle(): void
    {
        $city = $this->createCity();
        $location = $this->createLocation($city, 'treffpunkt');
        $token = $this->obtainAccessToken('location:write');

        $result = $this->callTool($token, 'update_location', [
            'citySlug' => $city->getMainSlugString(),
            'locationSlug' => 'treffpunkt',
            'location' => ['title' => 'Neuer Treffpunkt'],
        ]);

        self::assertFalse($result['isError'], $result['text']);

        $locationId = $location->getId();
        $this->em()->clear();
        $updated = $this->em()->getRepository(\App\Entity\Location::class)->find($locationId);
        self::assertSame('Neuer Treffpunkt', $updated?->getTitle());
    }

    public function testTooLongLocationDescriptionIsRejected(): void
    {
        $city = $this->createCity();
        $this->createLocation($city, 'treffpunkt');
        $token = $this->obtainAccessToken('location:write');
        $location = ['title' => 'Rathausmarkt', 'description' => str_repeat('a', TextLength::DESCRIPTION + 1)];

        foreach (['create_location' => [], 'update_location' => ['locationSlug' => 'treffpunkt']] as $tool => $arguments) {
            $result = $this->callTool($token, $tool, ['citySlug' => $city->getMainSlugString(), 'location' => $location] + $arguments);

            self::assertTrue($result['isError']);
            self::assertStringContainsString('location.description', $result['text']);
        }
    }

    public function testGetLocationReturnsIt(): void
    {
        $city = $this->createCity();
        $this->createLocation($city, 'treffpunkt');
        $token = $this->obtainAccessToken('city:read');

        $result = $this->callTool($token, 'get_location', [
            'citySlug' => $city->getMainSlugString(),
            'locationSlug' => 'treffpunkt',
        ]);

        self::assertFalse($result['isError'], $result['text']);
        self::assertSame('treffpunkt', $result['json']['slug']);
    }

    public function testCreateSubridePersists(): void
    {
        $city = $this->createCity();
        $ride = $this->createRide($city, '2026-09-01 19:00:00');
        $token = $this->obtainAccessToken('subride:write');

        $result = $this->callTool($token, 'create_subride', [
            'citySlug' => $city->getMainSlugString(),
            'rideIdentifier' => '2026-09-01',
            'subride' => ['title' => 'Anfahrt Süd', 'location' => 'Südbahnhof', 'dateTime' => '2026-09-01 18:00:00'],
        ]);

        self::assertFalse($result['isError'], $result['text']);
        self::assertCount(1, $this->em()->getRepository(\App\Entity\Subride::class)->findBy(['ride' => $ride]));
    }

    public function testCreateSubrideRejectsMissingLocation(): void
    {
        $city = $this->createCity();
        $this->createRide($city, '2026-09-01 19:00:00');
        $token = $this->obtainAccessToken('subride:write');

        $result = $this->callTool($token, 'create_subride', [
            'citySlug' => $city->getMainSlugString(),
            'rideIdentifier' => '2026-09-01',
            'subride' => ['title' => 'Ohne Ort', 'dateTime' => '2026-09-01 18:00:00'],
        ]);

        self::assertTrue($result['isError']);
    }

    public function testUpdateSubrideChangesTitle(): void
    {
        $city = $this->createCity();
        $ride = $this->createRide($city, '2026-09-01 19:00:00');
        $subride = $this->createSubride($ride);
        $token = $this->obtainAccessToken('subride:write');

        $result = $this->callTool($token, 'update_subride', [
            'citySlug' => $city->getMainSlugString(),
            'rideIdentifier' => '2026-09-01',
            'subrideId' => $subride->getId(),
            'subride' => ['title' => 'Anfahrt West'],
        ]);

        self::assertFalse($result['isError'], $result['text']);

        $subrideId = $subride->getId();
        $this->em()->clear();
        $updated = $this->em()->getRepository(\App\Entity\Subride::class)->find($subrideId);
        self::assertSame('Anfahrt West', $updated?->getTitle());
    }

    public function testCreateCityActivityPersistsAndUpdatesScore(): void
    {
        $city = $this->createCity();
        $token = $this->obtainAccessToken('activity:write');

        $result = $this->callTool($token, 'create_city_activity', [
            'citySlug' => $city->getMainSlugString(),
            'score' => 0.42,
            'details' => [
                ['signalType' => 'participation', 'normalizedScore' => 0.5, 'rawCount' => 10],
                ['signalType' => 'photo', 'normalizedScore' => 0.3, 'rawCount' => 4],
                ['signalType' => 'track', 'normalizedScore' => 0.2, 'rawCount' => 2],
                ['signalType' => 'social_feed', 'normalizedScore' => 0.7, 'rawCount' => 20],
            ],
        ]);

        self::assertFalse($result['isError'], $result['text']);
        self::assertCount(1, $this->em()->getRepository(CityActivity::class)->findBy(['city' => $city]));

        $cityId = $city->getId();
        $this->em()->clear();
        $reloaded = $this->em()->getRepository(\App\Entity\City::class)->find($cityId);
        self::assertSame(0.42, $reloaded?->getActivityScore());
    }

    public function testCreateCityActivityRejectsMissingSignal(): void
    {
        $city = $this->createCity();
        $token = $this->obtainAccessToken('activity:write');

        $result = $this->callTool($token, 'create_city_activity', [
            'citySlug' => $city->getMainSlugString(),
            'score' => 0.42,
            'details' => [
                ['signalType' => 'participation', 'normalizedScore' => 0.5, 'rawCount' => 10],
            ],
        ]);

        self::assertTrue($result['isError']);
        self::assertStringContainsString('Signaltyp', $result['text']);
    }

    public function testGetPostReturnsIt(): void
    {
        $city = $this->createCity();
        $post = $this->createPost($city, 'Sichtbar');
        $token = $this->obtainAccessToken('post:read');

        $result = $this->callTool($token, 'get_post', ['postId' => $post->getId()]);

        self::assertFalse($result['isError'], $result['text']);
        self::assertSame('Sichtbar', $result['json']['message']);
    }

    public function testDeleteTrackSoftDeletes(): void
    {
        $city = $this->createCity();
        $ride = $this->createRide($city, '2026-09-01 19:00:00');
        $track = $this->createTrack($ride);
        $trackId = $track->getId();
        $token = $this->obtainAccessToken('track:write');

        $result = $this->callTool($token, 'delete_track', ['trackId' => $trackId]);

        self::assertFalse($result['isError'], $result['text']);

        $this->em()->clear();
        $reloaded = $this->em()->getRepository(\App\Entity\Track::class)->find($trackId);
        self::assertTrue($reloaded?->getDeleted());
    }

    public function testUpdatePhotoRejectsTooLongDescription(): void
    {
        $city = $this->createCity();
        $photo = $this->createPhoto($this->createRide($city, '2026-09-01 19:00:00'), $city);

        $result = $this->callTool($this->obtainAccessToken('photo:write'), 'update_photo', [
            'photoId' => $photo->getId(),
            'photo' => ['description' => str_repeat('a', TextLength::DESCRIPTION + 1)],
        ]);

        self::assertTrue($result['isError']);
        self::assertStringContainsString('photo.description', $result['text']);
    }

    public function testUpdatePhotoChangesDescription(): void
    {
        $city = $this->createCity();
        $ride = $this->createRide($city, '2026-09-01 19:00:00');
        $photo = $this->createPhoto($ride, $city);
        $photoId = $photo->getId();
        $token = $this->obtainAccessToken('photo:write');

        $result = $this->callTool($token, 'update_photo', [
            'photoId' => $photoId,
            'photo' => ['description' => 'Schöner Ausblick'],
        ]);

        self::assertFalse($result['isError'], $result['text']);

        $this->em()->clear();
        $updated = $this->em()->getRepository(\App\Entity\Photo::class)->find($photoId);
        self::assertSame('Schöner Ausblick', $updated?->getDescription());
    }

    public function testDeletePhotoSoftDeletes(): void
    {
        $city = $this->createCity();
        $ride = $this->createRide($city, '2026-09-01 19:00:00');
        $photo = $this->createPhoto($ride, $city);
        $photoId = $photo->getId();
        $token = $this->obtainAccessToken('photo:write');

        $result = $this->callTool($token, 'delete_photo', ['photoId' => $photoId]);

        self::assertFalse($result['isError'], $result['text']);

        $this->em()->clear();
        $reloaded = $this->em()->getRepository(\App\Entity\Photo::class)->find($photoId);
        self::assertTrue($reloaded?->isDeleted());
        // Eigenes Foto des Administrators: seine Entscheidung als Hochladender,
        // keine Moderation (F25).
        self::assertFalse($reloaded->isHiddenByModeration());
    }

    public function testDeleteForeignPhotoIsAModerationDecision(): void
    {
        $city = $this->createCity();
        $ride = $this->createRide($city, '2026-09-01 19:00:00');
        $photo = $this->createPhoto($ride, $city);

        $uploader = new \App\Entity\User();
        $uploader->setUsername('mcp-uploader');
        $uploader->setEmail(uniqid('mcp-uploader-', true) . '@example.org');
        $uploader->setEnabled(true);
        $this->em()->persist($uploader);
        $photo->setUser($uploader);
        $this->em()->flush();

        $photoId = $photo->getId();
        $token = $this->obtainAccessToken('photo:write');

        $result = $this->callTool($token, 'delete_photo', ['photoId' => $photoId]);

        self::assertFalse($result['isError'], $result['text']);

        $this->em()->clear();
        $reloaded = $this->em()->getRepository(\App\Entity\Photo::class)->find($photoId);
        self::assertTrue($reloaded?->isDeleted());
        self::assertTrue($reloaded->isHiddenByModeration());
    }

    public function testUpdatePhotoDisablingOwnPhotoIsNoModerationDecision(): void
    {
        $city = $this->createCity();
        $ride = $this->createRide($city, '2026-09-01 19:00:00');
        $photo = $this->createPhoto($ride, $city);
        $photoId = $photo->getId();
        $token = $this->obtainAccessToken('photo:write');

        $result = $this->callTool($token, 'update_photo', [
            'photoId' => $photoId,
            'photo' => ['enabled' => false],
        ]);

        self::assertFalse($result['isError'], $result['text']);

        $this->em()->clear();
        $reloaded = $this->em()->getRepository(\App\Entity\Photo::class)->find($photoId);
        self::assertInstanceOf(\App\Entity\Photo::class, $reloaded);
        self::assertFalse($reloaded->isEnabled());
        self::assertFalse($reloaded->isHiddenByModeration());
    }

    public function testListRideWeatherReturnsIds(): void
    {
        $city = $this->createCity();
        $ride = $this->createRide($city, '2026-09-01 19:00:00');
        $weather = $this->createWeather($ride);
        $token = $this->obtainAccessToken('ride:read');

        $result = $this->callTool($token, 'list_ride_weather', [
            'citySlug' => $city->getMainSlugString(),
            'rideIdentifier' => '2026-09-01',
        ]);

        self::assertFalse($result['isError'], $result['text']);
        $ids = array_column($result['json'], 'id');
        self::assertContains($weather->getId(), $ids);
    }

    public function testUpdateWeatherChangesTemperature(): void
    {
        $city = $this->createCity();
        $ride = $this->createRide($city, '2026-09-01 19:00:00');
        $weather = $this->createWeather($ride);
        $weatherId = $weather->getId();
        $token = $this->obtainAccessToken('weather:write');

        $result = $this->callTool($token, 'update_weather', [
            'weatherId' => $weatherId,
            'weather' => ['temperatureMax' => 28.5],
        ]);

        self::assertFalse($result['isError'], $result['text']);

        $this->em()->clear();
        $updated = $this->em()->getRepository(Weather::class)->find($weatherId);
        self::assertSame(28.5, $updated?->getTemperatureMax());
    }

    public function testDeleteCycleRetiresItAndKeepsRides(): void
    {
        $city = $this->createCity();
        $cycle = $this->createCityCycle($city);
        $ride = $this->createRide($city, '2026-09-01 19:00:00');
        $ride->setCycle($cycle);
        $this->em()->flush();

        $cycleId = $cycle->getId();
        $rideId = $ride->getId();
        $token = $this->obtainAccessToken('cycle:write');

        $result = $this->callTool($token, 'delete_cycle', [
            'citySlug' => $city->getMainSlugString(),
            'cycleId' => $cycleId,
        ]);

        self::assertFalse($result['isError'], $result['text']);

        $this->em()->clear();
        $retired = $this->em()->getRepository(CityCycle::class)->find($cycleId);
        self::assertNotNull($retired?->getDisabledAt());
        self::assertNotNull($retired->getValidUntil());
        self::assertSame($cycleId, $this->em()->getRepository(Ride::class)->find($rideId)?->getCycle()?->getId());
    }

    public function testCreateRideEstimateReplacesTheOwnEstimate(): void
    {
        $city = $this->createCity();
        $ride = $this->createRide($city, '2026-09-01 19:00:00');
        $token = $this->obtainAccessToken('estimate:write');

        foreach ([120, 140] as $estimation) {
            $result = $this->callTool($token, 'create_ride_estimate', [
                'citySlug' => $city->getMainSlugString(),
                'rideIdentifier' => '2026-09-01',
                'estimation' => $estimation,
            ]);
            self::assertFalse($result['isError'], $result['text']);
        }

        $estimates = $this->em()->getRepository(RideEstimate::class)->findBy(['ride' => $ride]);
        self::assertCount(1, $estimates);
        self::assertSame(140, $estimates[0]->getEstimatedParticipants());
        self::assertSame($this->user->getId(), $estimates[0]->getUser()?->getId());
    }

    public function testCreatePostPersistsWithAuthor(): void
    {
        $city = $this->createCity();
        $ride = $this->createRide($city, '2026-09-01 19:00:00');
        $token = $this->obtainAccessToken('post:write');

        $result = $this->callTool($token, 'create_post', [
            'citySlug' => $city->getMainSlugString(),
            'rideIdentifier' => '2026-09-01',
            'post' => ['message' => 'Hallo Welt'],
        ]);

        self::assertFalse($result['isError'], $result['text']);

        $posts = $this->em()->getRepository(\App\Entity\Post::class)->findBy(['ride' => $ride]);
        self::assertCount(1, $posts);
        self::assertSame($this->user->getId(), $posts[0]->getUser()?->getId());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function rejectedPosts(): iterable
    {
        yield 'leer' => [['rideIdentifier' => '2026-09-01', 'post' => ['message' => '']]];
        yield 'ohne Ride' => [['post' => ['message' => 'Hallo']]];
        yield 'mit Zeitpunkt' => [['rideIdentifier' => '2026-09-01', 'post' => ['message' => 'Hallo', 'dateTime' => '2011-01-01']]];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('rejectedPosts')]
    public function testCreatePostRejects(array $arguments): void
    {
        $city = $this->createCity();
        $this->createRide($city, '2026-09-01 19:00:00');
        $token = $this->obtainAccessToken('post:write');

        $result = $this->callTool($token, 'create_post', ['citySlug' => $city->getMainSlugString()] + $arguments);

        self::assertTrue($result['isError']);
    }

    public function testUpdatePostChangesMessageAndNamesTheEditor(): void
    {
        $city = $this->createCity();
        $postId = $this->createPost($city, 'Alt')->getId();
        $token = $this->obtainAccessToken('post:write');

        $result = $this->callTool($token, 'update_post', [
            'postId' => $postId,
            'post' => ['message' => 'Neu'],
        ]);

        self::assertFalse($result['isError'], $result['text']);

        $this->em()->clear();
        $updated = $this->em()->getRepository(\App\Entity\Post::class)->find($postId);
        self::assertSame('Neu', $updated?->getText());
        self::assertSame($this->user->getId(), $updated->getUpdatedBy()?->getId());
    }

    public function testUpdatePostCannotSwitchVisibility(): void
    {
        $postId = $this->createPost($this->createCity())->getId();
        $token = $this->obtainAccessToken('post:write');

        $result = $this->callTool($token, 'update_post', ['postId' => $postId, 'post' => ['enabled' => false]]);

        self::assertTrue($result['isError']);

        $this->em()->clear();
        self::assertTrue($this->em()->getRepository(\App\Entity\Post::class)->find($postId)?->getEnabled());
    }

    public function testDeletePostWithdrawsIt(): void
    {
        $postId = $this->createPost($this->createCity())->getId();
        $token = $this->obtainAccessToken('post:write');

        $result = $this->callTool($token, 'delete_post', ['postId' => $postId]);

        self::assertFalse($result['isError'], $result['text']);

        $this->em()->clear();
        self::assertFalse($this->em()->getRepository(\App\Entity\Post::class)->find($postId)?->getEnabled());
    }

    public function testDeleteSocialProfileDisablesIt(): void
    {
        $profileId = $this->createSocialProfile($this->createCity())->getId();
        $token = $this->obtainAccessToken('socialnetwork:write');

        $result = $this->callTool($token, 'delete_social_profile', ['profileId' => $profileId]);

        self::assertFalse($result['isError'], $result['text']);

        $this->em()->clear();
        self::assertFalse($this->em()->getRepository(SocialNetworkProfile::class)->find($profileId)?->isEnabled());
    }

    public function testUpdateSocialProfileRegistersTheNewAddressAtFeeds(): void
    {
        $profile = $this->createSocialProfile($this->createCity());
        $profile->setFeedsProfileId(888001);
        $this->em()->flush();
        $profileId = $profile->getId();
        $token = $this->obtainAccessToken('socialnetwork:write');

        $networks = $this->createStub(NetworkManagerInterface::class);
        $networks->method('hasNetwork')->willReturn(true);
        static::getContainer()->set(NetworkManagerInterface::class, $networks);
        $feeds = $this->createMock(FeedsApiClientInterface::class);
        $feeds->expects(self::once())->method('createProfile')->with('https://example.org/neu', 'homepage')
            ->willReturn(Profile::fromApiResponse(['id' => 888002, 'identifier' => 'x']));
        $feeds->expects(self::once())->method('deleteProfile')->with(888001);
        static::getContainer()->set(FeedsApiClientInterface::class, $feeds);

        $result = $this->callTool($token, 'update_social_profile', [
            'profileId' => $profileId,
            'profile' => ['network' => 'homepage', 'identifier' => 'https://example.org/neu'],
        ]);
        self::assertFalse($result['isError'], $result['text']);

        $result = $this->callTool($token, 'update_social_profile', [
            'profileId' => $profileId,
            'profile' => ['identifier' => 'http://intern.local/'],
        ]);
        self::assertTrue($result['isError']);

        $this->em()->clear();
        $updated = $this->em()->getRepository(SocialNetworkProfile::class)->find($profileId);
        self::assertSame('https://example.org/neu', $updated?->getIdentifier());
        self::assertSame(888002, $updated->getFeedsProfileId());
    }

    public function testCreateSocialProfileRejectsAnUnknownNetwork(): void
    {
        $city = $this->createCity();
        $token = $this->obtainAccessToken('socialnetwork:write');

        $result = $this->callTool($token, 'create_social_profile', [
            'citySlug' => $city->getMainSlugString(),
            'profile' => ['network' => 'erfunden', 'identifier' => 'cm_hamburg'],
        ]);

        self::assertTrue($result['isError']);
        self::assertCount(0, $this->em()->getRepository(SocialNetworkProfile::class)->findBy(['city' => $city]));
    }

    public function testWritesAreLoggedWithoutContent(): void
    {
        $post = $this->createPost($this->createCity());
        $token = $this->obtainAccessToken('post:read post:write');

        $this->callTool($token, 'get_post', ['postId' => $post->getId()]);
        $this->callTool($token, 'update_post', ['postId' => $post->getId(), 'post' => ['message' => 'Geheimer Text']]);
        $this->callTool($token, 'update_post', ['postId' => $post->getId(), 'post' => ['message' => '']]);

        $rows = $this->em()->getConnection()->fetchAllAssociative(
            'SELECT user_id, client_id, tool, target, success FROM mcp_write_log WHERE user_id = ? ORDER BY id',
            [$this->user->getId()],
        );

        $entry = ['user_id' => $this->user->getId(), 'client_id' => 'mcp-test', 'tool' => 'update_post'];
        self::assertCount(2, $rows, 'Lesen steht nicht im Protokoll.');
        self::assertSame($entry, array_slice($rows[0], 0, 3, true));
        self::assertStringStartsWith(sprintf('postId=%d', $post->getId()), $rows[0]['target']);
        self::assertStringNotContainsString('Geheim', $rows[0]['target']);
        self::assertTrue($rows[0]['success']);
        self::assertFalse($rows[1]['success']);
    }

    public function testWriteToolRejectedWithoutScope(): void
    {
        $token = $this->obtainAccessToken('ride:read');

        $result = $this->callTool($token, 'create_city', [
            'citySlug' => $this->uniqueSlug(),
            'city' => ['city' => 'Bremen'],
        ]);

        self::assertTrue($result['isError']);
        self::assertStringContainsString('Fehlender Scope', $result['text']);
    }

    public function testWriteToolsRejectCoordinatesOutOfRange(): void
    {
        $city = $this->createCity();
        $ride = $this->createRide($city, '2026-09-01 19:00:00');
        $estimate = $this->createRideEstimate($ride, 123);
        $slug = $city->getMainSlugString();
        $token = $this->obtainAccessToken('estimate:write location:write post:write');
        $coordinates = ['latitude' => 9999, 'longitude' => 9.99];

        foreach ([
            ['create_ride_estimate', ['citySlug' => $slug, 'rideIdentifier' => '2026-09-01', 'estimation' => 5] + $coordinates],
            ['update_ride_estimate', ['estimateId' => $estimate->getId()] + $coordinates],
            ['create_location', ['citySlug' => $slug, 'location' => ['title' => 'Rathausmarkt'] + $coordinates]],
            ['create_post', ['citySlug' => $slug, 'rideIdentifier' => '2026-09-01', 'post' => ['message' => 'Hallo'] + $coordinates]],
        ] as [$tool, $arguments]) {
            $result = $this->callTool($token, $tool, $arguments);

            self::assertTrue($result['isError'], $tool);
            self::assertStringContainsString('latitude', $result['text'], $tool);
        }
    }

    public function testCreateCityNeedsATimezone(): void
    {
        $name = 'Ohnezeitzone' . substr(md5(uniqid('', true)), 0, 8);

        $result = $this->callTool($this->obtainAccessToken('city:write'), 'create_city', [
            'citySlug' => $this->uniqueSlug(),
            'region' => 'bayern',
            'city' => ['city' => $name],
        ]);

        self::assertTrue($result['isError']);
        self::assertStringContainsString('timezone', $result['text']);
        self::assertCount(0, $this->em()->getRepository(\App\Entity\City::class)->findBy(['city' => $name]));
    }

    public function testCityToolsRejectAnUnknownTimezone(): void
    {
        $city = $this->createCity();
        $token = $this->obtainAccessToken('city:write');

        foreach ([
            ['create_city', ['citySlug' => $this->uniqueSlug(), 'region' => 'bayern', 'city' => ['city' => 'Zeitzonenstadt', 'timezone' => 'Europe/Nirgendwo']]],
            ['update_city', ['citySlug' => $city->getMainSlugString(), 'city' => ['timezone' => 'Europe/Nirgendwo']]],
        ] as [$tool, $arguments]) {
            $result = $this->callTool($token, $tool, $arguments);

            self::assertTrue($result['isError'], $tool);
            self::assertStringContainsString('timezone', $result['text'], $tool);
        }
    }

    public function testCreateRideNeedsADateAndAFreeSlug(): void
    {
        $city = $this->createCity();
        $token = $this->obtainAccessToken('ride:write');
        $create = fn (array $ride): array => $this->callTool($token, 'create_ride', ['citySlug' => $city->getMainSlugString(), 'rideIdentifier' => 'sommertour', 'ride' => $ride]);

        $result = $create(['title' => 'Ohne Datum']);
        self::assertTrue($result['isError']);
        self::assertStringContainsString('dateTime', $result['text']);

        self::assertFalse($create(['title' => 'Mit Datum', 'dateTime' => '2031-05-07 17:00:00'])['isError']);

        $result = $create(['title' => 'Gleicher Slug', 'dateTime' => '2031-05-08 17:00:00']);
        self::assertTrue($result['isError']);
        self::assertStringContainsString('slug', $result['text']);

        self::assertSame(['Mit Datum'], array_map(static fn (Ride $ride): ?string => $ride->getTitle(), $this->em()->getRepository(Ride::class)->findBy(['city' => $city])));
    }
}
