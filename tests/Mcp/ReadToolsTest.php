<?php declare(strict_types=1);

namespace Tests\Mcp;

/**
 * Integrationstests der lesenden Tools gegen echte Entities.
 * Städte nutzen eindeutige Slugs, um Kollisionen mit CI-Fixtures zu vermeiden.
 */
final class ReadToolsTest extends AbstractMcpTestCase
{
    public function testGetCity(): void
    {
        $city = $this->createCity();
        $token = $this->obtainAccessToken('city:read');

        $result = $this->callTool($token, 'get_city', ['citySlug' => $city->getMainSlugString()]);

        self::assertFalse($result['isError'], $result['text']);
        self::assertIsArray($result['json']);
    }

    public function testGetCityUnknownIsError(): void
    {
        $token = $this->obtainAccessToken('city:read');

        $result = $this->callTool($token, 'get_city', ['citySlug' => 'gibt-es-sicher-nicht-xyz']);

        self::assertTrue($result['isError']);
        self::assertStringContainsString('Unbekannte Stadt', $result['text']);
    }

    public function testListCitiesReturnsArray(): void
    {
        $this->createCity();
        $token = $this->obtainAccessToken('city:read');

        $result = $this->callTool($token, 'list_cities', []);

        self::assertFalse($result['isError'], $result['text']);
        self::assertIsArray($result['json']);
        self::assertNotEmpty($result['json']);
    }

    public function testGetRide(): void
    {
        $city = $this->createCity();
        $this->createRide($city, '2026-09-01 19:00:00');
        $token = $this->obtainAccessToken('ride:read');

        $result = $this->callTool($token, 'get_ride', ['citySlug' => $city->getMainSlugString(), 'rideIdentifier' => '2026-09-01']);

        self::assertFalse($result['isError'], $result['text']);
        self::assertIsArray($result['json']);
    }

    public function testGetRideLeavesDisabledAndDeletedPhotosOut(): void
    {
        $city = $this->createCity();
        $ride = $this->createRide($city, '2026-09-01 19:00:00');
        $active = $this->createPhoto($ride, $city);
        $disabled = $this->createPhoto($ride, $city)->setEnabled(false);
        $deleted = $this->createPhoto($ride, $city)->setDeleted(true);
        $this->em()->flush();
        $token = $this->obtainAccessToken('ride:read');

        $result = $this->callTool($token, 'get_ride', ['citySlug' => $city->getMainSlugString(), 'rideIdentifier' => '2026-09-01']);

        self::assertFalse($result['isError'], $result['text']);
        $ids = array_column($result['json']['photos'], 'id');
        self::assertContains($active->getId(), $ids);
        self::assertNotContains($disabled->getId(), $ids);
        self::assertNotContains($deleted->getId(), $ids);
    }

    public function testGetRideUnknownIsError(): void
    {
        $token = $this->obtainAccessToken('ride:read');

        $result = $this->callTool($token, 'get_ride', ['citySlug' => 'gibt-es-nicht-xyz', 'rideIdentifier' => '2026-01-01']);

        self::assertTrue($result['isError']);
        self::assertStringContainsString('Kein Ride gefunden', $result['text']);
    }

    public function testListRidesReturnsArray(): void
    {
        $city = $this->createCity();
        $this->createRide($city, '2026-09-01 19:00:00');
        $token = $this->obtainAccessToken('ride:read');

        $result = $this->callTool($token, 'list_rides', ['citySlug' => $city->getMainSlugString()]);

        self::assertFalse($result['isError'], $result['text']);
        self::assertIsArray($result['json']);
        self::assertNotEmpty($result['json']);
    }

    public function testGetCurrentRide(): void
    {
        $city = $this->createCity();
        // Relative to today: a fixed date turns into a past ride and the tool finds no current one
        $this->createRide($city, (new \DateTime('+7 days'))->format('Y-m-d 19:00:00'));
        $token = $this->obtainAccessToken('ride:read');

        $result = $this->callTool($token, 'get_current_ride', ['citySlug' => $city->getMainSlugString()]);

        self::assertFalse($result['isError'], $result['text']);
    }

    public function testListPostsReturnsArray(): void
    {
        $token = $this->obtainAccessToken('post:read');

        $result = $this->callTool($token, 'list_posts', []);

        self::assertFalse($result['isError'], $result['text']);
        self::assertIsArray($result['json']);
    }

    public function testListTracksReturnsArray(): void
    {
        $token = $this->obtainAccessToken('track:read');

        $result = $this->callTool($token, 'list_tracks', []);

        self::assertFalse($result['isError'], $result['text']);
        self::assertIsArray($result['json']);
    }

    public function testListLocations(): void
    {
        $city = $this->createCity();
        $this->createLocation($city);
        $token = $this->obtainAccessToken('city:read');

        $result = $this->callTool($token, 'list_locations', ['citySlug' => $city->getMainSlugString()]);

        self::assertFalse($result['isError'], $result['text']);
        self::assertCount(1, $result['json']);
    }

    public function testListCityCycles(): void
    {
        $city = $this->createCity();
        $this->createCityCycle($city);
        $token = $this->obtainAccessToken('city:read');

        $result = $this->callTool($token, 'list_city_cycles', ['citySlug' => $city->getMainSlugString()]);

        self::assertFalse($result['isError'], $result['text']);
        self::assertCount(1, $result['json']);
    }

    public function testListSubrides(): void
    {
        $city = $this->createCity();
        $ride = $this->createRide($city, '2026-09-01 19:00:00');
        $this->createSubride($ride);
        $token = $this->obtainAccessToken('ride:read');

        $result = $this->callTool($token, 'list_subrides', ['citySlug' => $city->getMainSlugString(), 'rideIdentifier' => '2026-09-01']);

        self::assertFalse($result['isError'], $result['text']);
        self::assertCount(1, $result['json']);
    }

    public function testListRideTracks(): void
    {
        $city = $this->createCity();
        $ride = $this->createRide($city, '2026-09-01 19:00:00');
        $this->createTrack($ride);
        $token = $this->obtainAccessToken('track:read');

        $result = $this->callTool($token, 'list_ride_tracks', ['citySlug' => $city->getMainSlugString(), 'rideIdentifier' => '2026-09-01']);

        self::assertFalse($result['isError'], $result['text']);
        self::assertCount(1, $result['json']);
    }

    public function testGetTrack(): void
    {
        $city = $this->createCity();
        $ride = $this->createRide($city, '2026-09-01 19:00:00');
        $track = $this->createTrack($ride);
        $token = $this->obtainAccessToken('track:read');

        $result = $this->callTool($token, 'get_track', ['trackId' => $track->getId()]);

        self::assertFalse($result['isError'], $result['text']);
        self::assertIsArray($result['json']);
    }

    public function testGetTrackHidesDisabledAndDeletedTracks(): void
    {
        $city = $this->createCity();
        $ride = $this->createRide($city, '2026-09-01 19:00:00');
        $disabled = $this->createTrack($ride)->setEnabled(false);
        $deleted = $this->createTrack($ride)->setDeleted(true);
        static::getContainer()->get('doctrine')->getManager()->flush();
        $token = $this->obtainAccessToken('track:read');

        foreach ([$disabled, $deleted] as $track) {
            $result = $this->callTool($token, 'get_track', ['trackId' => $track->getId()]);

            self::assertTrue($result['isError']);
            self::assertStringContainsString('nicht gefunden', $result['text']);
        }
    }

    public function testGetTrackUnknownIsError(): void
    {
        $token = $this->obtainAccessToken('track:read');

        $result = $this->callTool($token, 'get_track', ['trackId' => 999999]);

        self::assertTrue($result['isError']);
        self::assertStringContainsString('nicht gefunden', $result['text']);
    }

    public function testListRidePhotos(): void
    {
        $city = $this->createCity();
        $ride = $this->createRide($city, '2026-09-01 19:00:00');
        $this->createPhoto($ride, $city);
        $token = $this->obtainAccessToken('photo:read');

        $result = $this->callTool($token, 'list_ride_photos', ['citySlug' => $city->getMainSlugString(), 'rideIdentifier' => '2026-09-01']);

        self::assertFalse($result['isError'], $result['text']);
        self::assertCount(1, $result['json']);
    }

    /**
     * F2 (21.12.2026): list_ride_photos und list_photos serialisierten ohne
     * Gruppen und gaben backup_name aus, den Namen des unzensierten Originals.
     */
    public function testNoPhotoToolExposesTheBackupOfTheOriginal(): void
    {
        $city = $this->createCity();
        $ride = $this->createRide($city, '2026-09-01 19:00:00');
        $photo = $this->createPhoto($ride, $city);
        $photo->setBackupName('mcp-unzensiert-original.jpg');
        $photo->setBackupSize(4711);
        $photo->setBackupMimeType('image/jpeg');
        $this->em()->flush();

        $calls = [
            ['photo:read', 'list_ride_photos', ['citySlug' => $city->getMainSlugString(), 'rideIdentifier' => '2026-09-01']],
            ['photo:read', 'list_photos', ['citySlug' => $city->getMainSlugString(), 'size' => 100]],
            ['photo:read', 'get_photo', ['photoId' => $photo->getId()]],
            ['ride:read', 'get_ride', ['citySlug' => $city->getMainSlugString(), 'rideIdentifier' => '2026-09-01']],
        ];

        foreach ($calls as [$scope, $tool, $arguments]) {
            $result = $this->callTool($this->obtainAccessToken($scope), $tool, $arguments);

            self::assertFalse($result['isError'], $tool . ': ' . $result['text']);
            self::assertStringContainsString((string) $photo->getId(), $result['text'], $tool);
            self::assertStringNotContainsString('mcp-unzensiert-original', $result['text'], $tool);
            self::assertStringNotContainsString('backup', $result['text'], $tool);
            self::assertStringNotContainsString('updated_at', $result['text'], $tool);
        }
    }

    public function testGetPhoto(): void
    {
        $city = $this->createCity();
        $ride = $this->createRide($city, '2026-09-01 19:00:00');
        $photo = $this->createPhoto($ride, $city);
        $token = $this->obtainAccessToken('photo:read');

        $result = $this->callTool($token, 'get_photo', ['photoId' => $photo->getId()]);

        self::assertFalse($result['isError'], $result['text']);
        self::assertIsArray($result['json']);
    }
}
