<?php declare(strict_types=1);

namespace Tests\Security\ApiToken;

use App\Criticalmass\TextParser\TextLength;
use App\Entity\Board;
use App\Entity\City;
use App\Entity\CityCycle;
use App\Entity\Photo;
use App\Entity\Post;
use App\Entity\Ride;
use App\Entity\RideEstimate;
use App\Entity\SocialNetworkProfile;
use App\Entity\Thread;
use App\Entity\Track;
use App\Security\ApiToken\ApiScope;
use App\Security\ServiceToken\ServiceToken;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Schreiben mit einem API-Token: nur mit freigegebenem Recht, nur an Eigenem und
 * nie weiter, als es die Webseite dem Konto erlaubt.
 */
final class ApiTokenWriteTest extends AbstractApiTokenTestCase
{
    private function token(ApiScope $scope, string $email = self::USER): string
    {
        return $this->createApiToken([$scope], [$scope], $email)[1];
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function ownedBy(string $class, string $email): object
    {
        $object = $this->em()->getRepository($class)->findOneBy(['user' => $this->user($email)], ['id' => 'ASC']);
        self::assertInstanceOf($class, $object);

        return $object;
    }

    /**
     * Eine eigene Tour mit Slug: Ueber das Datum waere sie nicht eindeutig, weil
     * andere Tests weitere Touren am selben Tag hinterlassen koennen.
     *
     * @return array{Ride, string}
     */
    private function ride(): array
    {
        $city = $this->em()->getRepository(City::class)->findOneBy(['city' => 'Hamburg']);
        self::assertInstanceOf(City::class, $city);

        $ride = (new Ride())
            ->setCity($city)
            ->setTitle('Tour fuer API-Tokens')
            ->setSlug('api-token-tour')
            ->setDateTime(new \DateTime('2031-03-28 18:00:00'));
        $this->em()->persist($ride);
        $this->em()->flush();

        return [$ride, sprintf('/api/%s/%s', $city->getMainSlugString(), $ride->getSlug())];
    }

    private function column(string $sql, ?int $id): mixed
    {
        return $this->connection()->fetchOne($sql, [$id]);
    }

    public function testWritingNeedsTheGrantedScopeEvenWhileReadingIsNotEnforced(): void
    {
        $photo = $this->ownedBy(Photo::class, self::USER);
        $path = sprintf('/api/photo/%d', $photo->getId());
        [$apiToken, $pending] = $this->createApiToken([ApiScope::PhotoWrite]);

        self::assertSame(401, $this->api('DELETE', $path));
        self::assertSame(403, $this->api('DELETE', $path, $pending));
        self::assertSame(403, $this->api('DELETE', $path, $this->token(ApiScope::PhotoRead)));
        self::assertSame('photo:write', $this->connection()->fetchOne('SELECT missing_scope FROM api_access_log WHERE api_token_id = ?', [$apiToken->getId()]));
        self::assertFalse((bool) $this->column('SELECT deleted FROM photo WHERE id = ?', $photo->getId()));

        self::assertSame(200, $this->api('DELETE', $path, $this->token(ApiScope::PhotoWrite)));
        self::assertTrue((bool) $this->column('SELECT deleted FROM photo WHERE id = ?', $photo->getId()));
    }

    /**
     * F25: Ein Nutzer-Token schreibt als Hochladender. Was die Moderation
     * ausgeblendet hat, schaltet es nicht wieder ein — weder ueber `enabled`
     * noch ueber `deleted`.
     */
    public function testAUserTokenCannotRevertAModerationDecision(): void
    {
        $photo = $this->ownedBy(Photo::class, self::USER);
        $path = sprintf('/api/photo/%d', $photo->getId());
        $this->connection()->executeStatement('UPDATE photo SET enabled = false, deleted = true, hiddenbymoderation = true WHERE id = ?', [$photo->getId()]);
        $this->em()->clear();
        $token = $this->token(ApiScope::PhotoWrite);

        self::assertSame(403, $this->api('POST', $path, $token, ['enabled' => true]));
        self::assertSame(403, $this->api('POST', $path, $token, ['deleted' => false]));

        self::assertFalse((bool) $this->column('SELECT enabled FROM photo WHERE id = ?', $photo->getId()));
        self::assertTrue((bool) $this->column('SELECT deleted FROM photo WHERE id = ?', $photo->getId()));
        self::assertTrue((bool) $this->column('SELECT hiddenbymoderation FROM photo WHERE id = ?', $photo->getId()));
    }

    public function testAUserTokenHidingItsOwnPhotoIsNoModerationDecision(): void
    {
        $photo = $this->ownedBy(Photo::class, self::USER);
        $path = sprintf('/api/photo/%d', $photo->getId());

        self::assertSame(200, $this->api('DELETE', $path, $this->token(ApiScope::PhotoWrite)));

        self::assertTrue((bool) $this->column('SELECT deleted FROM photo WHERE id = ?', $photo->getId()));
        self::assertFalse((bool) $this->column('SELECT hiddenbymoderation FROM photo WHERE id = ?', $photo->getId()));
    }

    /** Ein Dienst-Token (activity, weather-fetcher, ...) schreibt als Moderation. */
    public function testAServiceTokenHidingAPhotoIsAModerationDecision(): void
    {
        $photo = $this->ownedBy(Photo::class, self::USER);
        $path = sprintf('/api/photo/%d', $photo->getId());

        $this->client->request('DELETE', $path, [], [], ['HTTP_' . strtoupper(str_replace('-', '_', ServiceToken::HEADER)) => 'test-service-token']);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        self::assertTrue((bool) $this->column('SELECT deleted FROM photo WHERE id = ?', $photo->getId()));
        self::assertTrue((bool) $this->column('SELECT hiddenbymoderation FROM photo WHERE id = ?', $photo->getId()));
    }

    public function testAUserTokenCannotEnableARideCancelledByAService(): void
    {
        [$ride, $path] = $this->ride();
        $service = ['HTTP_' . strtoupper(str_replace('-', '_', ServiceToken::HEADER)) => 'test-service-token'];
        $token = $this->token(ApiScope::RideWrite);

        $this->client->request('POST', $path . '/enabled', [], [], $service, '{"enabled":false}');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertTrue((bool) $this->column('SELECT disabledbymoderation FROM ride WHERE id = ?', $ride->getId()));

        self::assertSame(403, $this->api('POST', $path . '/enabled', $token, ['enabled' => true]));
        self::assertFalse((bool) $this->column('SELECT enabled FROM ride WHERE id = ?', $ride->getId()));

        $this->client->request('POST', $path . '/enabled', [], [], $service, '{"enabled":true}');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertFalse((bool) $this->column('SELECT disabledbymoderation FROM ride WHERE id = ?', $ride->getId()));

        // Was ein Konto absagt, nimmt ein Konto auch zurueck.
        self::assertSame(200, $this->api('POST', $path . '/enabled', $token, ['enabled' => false]));
        self::assertFalse((bool) $this->column('SELECT disabledbymoderation FROM ride WHERE id = ?', $ride->getId()));
        self::assertSame(200, $this->api('POST', $path . '/enabled', $token, ['enabled' => true]));
    }

    public function testAUserTokenCannotChangeACycleEndedByAnAdministrator(): void
    {
        $cycle = $this->em()->getRepository(CityCycle::class)->findOneBy([], ['id' => 'ASC']);
        self::assertInstanceOf(CityCycle::class, $cycle);
        $path = sprintf('/api/%s/cycles/%d', $cycle->getCity()->getMainSlugString(), $cycle->getId());
        $this->connection()->executeStatement('UPDATE city_cycle SET disabledbymoderation = true, validuntil = ? WHERE id = ?', ['2026-01-31', $cycle->getId()]);
        $this->em()->clear();

        self::assertSame(403, $this->api('POST', $path, $this->token(ApiScope::CycleWrite), ['validUntil' => null]));
        $this->em()->clear();
        self::assertSame(403, $this->api('DELETE', $path, $this->token(ApiScope::CycleWrite)));
    }

    /** @return iterable<string, array{class-string, string, ApiScope}> */
    public static function ownedObjects(): iterable
    {
        yield 'Foto' => [Photo::class, '/api/photo/%d', ApiScope::PhotoWrite];
        yield 'Beitrag' => [Post::class, '/api/post/%d', ApiScope::PostWrite];
        yield 'Schaetzung' => [RideEstimate::class, '/api/estimate/%d', ApiScope::EstimateWrite];
        yield 'Track' => [Track::class, '/api/track/%d', ApiScope::TrackWrite];
    }

    /** @param class-string $class */
    #[DataProvider('ownedObjects')]
    public function testForeignObjectsAreOutOfReachEvenForAdministrators(string $class, string $path, ApiScope $scope): void
    {
        $path = sprintf($path, $this->ownedBy($class, self::USER)->getId());

        self::assertSame(403, $this->api('DELETE', $path, $this->token($scope, self::OTHER_USER)));
        self::assertSame(403, $this->api('DELETE', $path, $this->token($scope, self::ADMIN)));
        self::assertSame(200, $this->api('DELETE', $path, $this->token($scope)));
    }

    /** @return iterable<string, array{string, string}> */
    public static function serviceEndpoints(): iterable
    {
        yield 'Stadt abschalten' => ['POST', '/api/hamburg/enabled'];
        yield 'Aktivitaetswert' => ['POST', '/api/city/hamburg/activity'];
        yield 'Treffpunkt' => ['PUT', '/api/hamburg/location'];
        yield 'Wetter' => ['DELETE', '/api/weather/1'];
    }

    #[DataProvider('serviceEndpoints')]
    public function testServiceEndpointsStayClosed(string $method, string $path): void
    {
        $all = ApiScope::cases();

        self::assertSame(403, $this->api($method, $path, $this->createApiToken($all, $all)[1], ['enabled' => false]));
        self::assertStringContainsString('"scope":"service"', (string) $this->client->getResponse()->getContent());
    }

    public function testPostsCarryTheAuthorAndAreOnlyWithdrawn(): void
    {
        [$ride] = $this->ride();
        $slug = $ride->getCity()->getMainSlugString();
        $identifier = $ride->getSlug();
        $token = $this->token(ApiScope::PostWrite);

        self::assertSame(400, $this->api('PUT', sprintf('/api/%s/post', $slug), $token, ['message' => 'Ohne Tour']));
        self::assertSame(403, $this->api('PUT', sprintf('/api/%s/post', $slug), $token, ['message' => 'Alt', 'rideIdentifier' => $identifier, 'dateTime' => '2011-01-01']));
        self::assertSame(200, $this->api('PUT', sprintf('/api/%s/post', $slug), $token, ['message' => 'Hallo', 'rideIdentifier' => $identifier]));

        $id = (int) $this->connection()->fetchOne('SELECT MAX(id) FROM post');
        self::assertSame($this->user(self::USER)->getId(), (int) $this->column('SELECT user_id FROM post WHERE id = ?', $id));

        self::assertSame(200, $this->api('POST', sprintf('/api/post/%d', $id), $token, ['message' => 'Hallo!']));
        self::assertSame(200, $this->api('DELETE', sprintf('/api/post/%d', $id), $token));
        self::assertSame(0, (int) $this->column('SELECT COUNT(*) FROM post WHERE enabled AND id = ?', $id));
        self::assertSame(1, (int) $this->column('SELECT COUNT(*) FROM post WHERE id = ?', $id), 'zurueckgezogen, nicht geloescht');
        self::assertSame(403, $this->api('POST', sprintf('/api/post/%d', $id), $token, ['enabled' => true]), 'nicht wieder einschaltbar');
    }

    public function testPostsHaveAMaximumLengthAndNeedAnActiveCity(): void
    {
        [$ride] = $this->ride();
        $path = sprintf('/api/%s/post', $ride->getCity()->getMainSlugString());
        $token = $this->token(ApiScope::PostWrite);
        $payload = ['message' => 'Hallo', 'rideIdentifier' => $ride->getSlug()];

        self::assertSame(400, $this->api('PUT', $path, $token, ['message' => str_repeat('a', TextLength::POST + 1)] + $payload));
        self::assertSame(200, $this->api('PUT', $path, $token, $payload));

        $this->connection()->executeStatement('UPDATE ride SET enabled = false WHERE id = ?', [$ride->getId()]);
        $this->em()->clear();

        self::assertSame(200, $this->api('PUT', $path, $token, $payload), 'abgesagte Touren bleiben kommentierbar');

        $this->connection()->executeStatement('UPDATE city SET enabled = false WHERE id = ?', [$ride->getCity()->getId()]);
        $this->em()->clear();

        self::assertSame(404, $this->api('PUT', $path, $token, $payload), 'abgeschaltete Staedte gibt es fuer Tokens nicht');
    }

    /** @return iterable<string, array{string, int}> */
    public static function threadStates(): iterable
    {
        yield 'offen' => ['UPDATE thread SET locked = false WHERE id = :thread', 200];
        yield 'geschlossen' => ['UPDATE thread SET locked = true WHERE id = :thread', 403];
        yield 'zurueckgezogen' => ['UPDATE thread SET enabled = false WHERE id = :thread', 403];
        yield 'Beitrag entfernt' => ['UPDATE post SET enabled = false WHERE thread_id = :thread', 403];
    }

    #[DataProvider('threadStates')]
    public function testPostsAreEditableOnlyWhileTheirThreadIsOpen(string $sql, int $status): void
    {
        $thread = (new Thread())
            ->setTitle('Thema fuer API-Tokens')
            ->setSlug('api-token-thema')
            ->setBoard($this->em()->getRepository(Board::class)->findOneBy(['enabled' => true]));
        $post = (new Post())->setUser($this->user(self::USER))->setText('Vorher');
        $post->setThread($thread);
        $this->em()->persist($thread);
        $this->em()->persist($post);
        $this->em()->flush();
        $id = $post->getId();

        $token = $this->token(ApiScope::PostWrite);
        $this->connection()->executeStatement($sql, ['thread' => $thread->getId()]);
        $this->em()->clear();

        self::assertSame($status, $this->api('POST', sprintf('/api/post/%d', $id), $token, ['message' => 'Nachher']));
        self::assertSame(200 === $status ? 'Nachher' : 'Vorher', $this->column('SELECT message FROM post WHERE id = ?', $id));
    }

    public function testOneEstimatePerRide(): void
    {
        [$ride] = $this->ride();
        $token = $this->token(ApiScope::EstimateWrite);
        $path = sprintf('/api/estimate?rideId=%d', $ride->getId());
        $sql = 'SELECT COUNT(*) FROM ride_estimate WHERE ride_id = ? AND user_id = ' . $this->user(self::USER)->getId();

        self::assertSame(400, $this->api('POST', $path, $token, ['estimation' => -5]));
        self::assertSame(200, $this->api('POST', $path, $token, ['estimation' => 120]));
        $count = $this->column($sql, $ride->getId());
        self::assertSame(200, $this->api('POST', $path, $token, ['estimation' => 140]));
        self::assertSame($count, $this->column($sql, $ride->getId()));
        self::assertStringContainsString('140', (string) $this->client->getResponse()->getContent());
        self::assertStringNotContainsString(self::USER, (string) $this->client->getResponse()->getContent());
    }

    public function testRideUpdateNamesTheEditor(): void
    {
        [$ride, $path] = $this->ride();

        self::assertSame(200, $this->api('POST', $path, $this->token(ApiScope::RideWrite, self::OTHER_USER), ['title' => 'Neuer Titel']));
        self::assertSame('Neuer Titel', $this->column('SELECT title FROM ride WHERE id = ?', $ride->getId()));
        self::assertSame($this->user(self::OTHER_USER)->getId(), (int) $this->column('SELECT user_id FROM ride WHERE id = ?', $ride->getId()));
    }

    public function testAUserTokenCannotChangeAFutureEndDateSetByAnAdministrator(): void
    {
        $cycle = $this->em()->getRepository(CityCycle::class)->findOneBy([], ['id' => 'ASC']);
        self::assertInstanceOf(CityCycle::class, $cycle);
        $path = sprintf('/api/%s/cycles/%d', $cycle->getCity()->getMainSlugString(), $cycle->getId());
        $end = (new \DateTime('+30 days'))->format('Y-m-d');
        $this->connection()->executeStatement('UPDATE city_cycle SET disabledbymoderation = true, validuntil = ? WHERE id = ?', [$end, $cycle->getId()]);
        $this->em()->clear();

        self::assertSame(403, $this->api('POST', $path, $this->token(ApiScope::CycleWrite), ['validUntil' => null]));
        $this->em()->clear();
        self::assertSame(403, $this->api('DELETE', $path, $this->token(ApiScope::CycleWrite)));
        self::assertSame($end, substr((string) $this->column('SELECT validuntil FROM city_cycle WHERE id = ?', $cycle->getId()), 0, 10));

        $this->em()->clear();
        self::assertSame(200, $this->api('POST', $path, $this->token(ApiScope::CycleWrite), ['location' => 'Neuer Treffpunkt']));
    }

    public function testCycleIsRetiredInsteadOfDeleted(): void
    {
        $cycle = $this->em()->getRepository(CityCycle::class)->findOneBy([], ['id' => 'ASC']);
        self::assertInstanceOf(CityCycle::class, $cycle);

        $path = sprintf('/api/%s/cycles/%d', $cycle->getCity()->getMainSlugString(), $cycle->getId());
        self::assertSame(200, $this->api('DELETE', $path, $this->token(ApiScope::CycleWrite)));
        self::assertNotNull($this->column('SELECT disabledat FROM city_cycle WHERE id = ?', $cycle->getId()) ?: null);
        self::assertNotNull($this->column('SELECT validuntil FROM city_cycle WHERE id = ?', $cycle->getId()) ?: null);
    }

    public function testSocialNetworkProfileIsValidatedAndOnlyDisabled(): void
    {
        $city = $this->em()->getRepository(City::class)->findOneBy(['city' => 'Hamburg']);
        self::assertInstanceOf(City::class, $city);
        $profile = (new SocialNetworkProfile())->setCity($city)->setNetwork('homepage')->setIdentifier('https://example.org');
        $this->em()->persist($profile);
        $this->em()->flush();

        $path = sprintf('/api/%s/socialnetwork-profiles/%d', $city->getMainSlugString(), $profile->getId());
        $token = $this->token(ApiScope::SocialNetworkWrite);

        self::assertSame(400, $this->api('POST', $path, $token, ['network' => 'erfunden']));
        self::assertSame(200, $this->api('DELETE', $path, $token));
        self::assertSame(1, (int) $this->column('SELECT COUNT(*) FROM social_network_profile WHERE NOT enabled AND id = ?', $profile->getId()));
    }

    public function testNewCityNeedsARegion(): void
    {
        $token = $this->token(ApiScope::CityWrite);
        $city = ['city' => 'Neustadt Test', 'latitude' => 48.1, 'longitude' => 11.5, 'timezone' => 'Europe/Berlin'];

        self::assertSame(400, $this->api('PUT', '/api/neustadt-test', $token, $city));
        self::assertSame(400, $this->api('PUT', '/api/neustadt-test', $token, $city + ['region' => 'germany']), 'ein Land ist keine Region');
        self::assertSame(200, $this->api('PUT', '/api/neustadt-test', $token, $city + ['region' => 'bayern']), (string) $this->client->getResponse()->getContent());
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM city WHERE city = ? AND region_id IS NOT NULL AND user_id = ?', ['Neustadt Test', $this->user(self::USER)->getId()]));
    }

    public function testNewCityNeedsAFreeAndUsableSlug(): void
    {
        $token = $this->token(ApiScope::CityWrite);
        $city = ['latitude' => 48.1, 'longitude' => 11.5, 'timezone' => 'Europe/Berlin', 'region' => 'bayern'];
        $cities = 'SELECT COUNT(*) FROM city';
        $before = $this->connection()->fetchOne($cities);

        self::assertSame(409, $this->api('PUT', '/api/noch-frei', $token, $city + ['city' => 'Hamburg']));
        self::assertSame(400, $this->api('PUT', '/api/noch-frei', $token, $city + ['city' => '***']));
        self::assertSame(400, $this->api('PUT', '/api/noch-frei', $token, $city + ['city' => 'Langer Name' . str_repeat('!', 50)]));
        self::assertSame($before, $this->connection()->fetchOne($cities));
    }

    /** @return iterable<string, array{string, ApiScope, string, array<string, mixed>}> */
    public static function newEntries(): iterable
    {
        yield 'Zyklus' => ['create_cycle', ApiScope::CycleWrite, '/api/hamburg/cycles', ['dayOfWeek' => 5, 'weekOfMonth' => 0, 'location' => 'Rathaus', 'latitude' => 53.5, 'longitude' => 9.9]];
        yield 'Tour' => ['create_ride', ApiScope::RideWrite, '/api/hamburg/2031-05-07', ['title' => 'Grenztour', 'dateTime' => 1935939600]];
        yield 'Mini-Mass' => ['create_subride', ApiScope::SubrideWrite, '{ride}/subride', ['title' => 'Grenzmasse', 'location' => 'Altona', 'dateTime' => '2031-03-28 17:30:00']];
    }

    /** @param array<string, mixed> $payload */
    #[DataProvider('newEntries')]
    public function testCyclesRidesAndMiniMassesAreLimitedPerAccount(string $limiter, ApiScope $scope, string $path, array $payload): void
    {
        [, $ridePath] = $this->ride();
        $path = str_replace('{ride}', $ridePath, $path);
        $this->em()->clear();
        $token = $this->token($scope);

        self::assertSame(200, $this->api('PUT', $path, $token, $payload), (string) $this->client->getResponse()->getContent());
        $this->em()->clear();

        $bucket = static::getContainer()->get('limiter.' . $limiter)->create('user-' . $this->user(self::USER)->getId());
        $bucket->consume($bucket->consume(0)->getRemainingTokens());

        if ('create_ride' === $limiter) {
            $path = '/api/hamburg/2031-05-08';
            $payload['dateTime'] += 86400;
        }

        self::assertSame(429, $this->api('PUT', $path, $token, $payload));
    }

    public function testNewEntriesAreLimitedPerAccountExceptForAdministrators(): void
    {
        $city = ['latitude' => 48.1, 'longitude' => 11.5, 'timezone' => 'Europe/Berlin', 'region' => 'bayern'];

        foreach ([[self::USER, 429], [self::ADMIN, 200]] as [$email, $status]) {
            static::getContainer()->get('limiter.create_city')->create('user-' . $this->user($email)->getId())->consume(50);
            $name = 'Grenzstadt ' . $status;

            self::assertSame($status, $this->api('PUT', '/api/grenzstadt-' . $status, $this->token(ApiScope::CityWrite, $email), $city + ['city' => $name]));
            self::assertSame(200 === $status ? 1 : 0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM city WHERE city = ?', [$name]));
            $this->em()->clear();
        }
    }

    /** Das Recht am Token zaehlt, nicht die Rolle des Kontos. */
    public function testATokenOfAnAdministratorCannotEditAWithdrawnPost(): void
    {
        [$ride] = $this->ride();
        $token = $this->token(ApiScope::PostWrite, self::ADMIN);
        $post = (new Post())->setUser($this->user(self::ADMIN))->setRide($ride)->setText('Eigener Beitrag');
        $this->em()->persist($post);
        $this->em()->flush();
        $path = sprintf('/api/post/%d', $post->getId());

        self::assertSame(200, $this->api('POST', $path, $token, ['message' => 'Offen']));

        $this->connection()->executeStatement('UPDATE post SET enabled = false WHERE id = ?', [$post->getId()]);
        $this->em()->clear();

        self::assertSame(403, $this->api('POST', $path, $token, ['message' => 'Zurueckgezogen']));
        self::assertSame('Offen', $this->column('SELECT message FROM post WHERE id = ?', $post->getId()));
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function serviceFieldsOfARide(): iterable
    {
        foreach (['estimated_participants', 'estimatedParticipants', 'estimated_distance', 'estimatedDistance', 'estimated_duration', 'estimatedDuration', 'Estimated_participants', 'estimated__distance'] as $field) {
            yield $field => [$field, 12];
        }

        yield 'slug' => ['slug', 'anderer-slug'];
        yield 'Slug' => ['Slug', 'anderer-slug'];
    }

    #[DataProvider('serviceFieldsOfARide')]
    public function testCalculatedFieldsAndTheSlugOfARideAreForServices(string $field, mixed $value): void
    {
        [$ride, $path] = $this->ride();
        $token = $this->token(ApiScope::RideWrite, self::ADMIN);
        $stored = fn (): array => (array) $this->connection()->fetchAssociative('SELECT slug, estimatedparticipants, estimateddistance, estimatedduration FROM ride WHERE id = ?', [$ride->getId()]);
        $before = $stored();

        self::assertSame(403, $this->api('POST', $path, $token, [$field => $value]));
        self::assertSame(403, $this->api('PUT', '/api/hamburg/2031-05-07', $token, ['title' => 'Mit Dienstfeld', $field => $value]));
        self::assertSame($before, $stored());
        self::assertSame(0, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM ride WHERE title = 'Mit Dienstfeld'"));

        $this->client->request('POST', $path, [], [], ['HTTP_' . strtoupper(str_replace('-', '_', ServiceToken::HEADER)) => 'test-service-token'], (string) json_encode([$field => $value]));
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertNotSame($before, $stored());
    }

    public function testATokenCreatesRidesByDateOnly(): void
    {
        $token = $this->token(ApiScope::RideWrite);

        self::assertSame(403, $this->api('PUT', '/api/hamburg/eigener-slug', $token, ['title' => 'Mit Slug', 'dateTime' => '2031-05-07 17:00:00']));
        self::assertSame(200, $this->api('PUT', '/api/hamburg/2031-05-07', $token, ['title' => 'Nur mit Datum']), (string) $this->client->getResponse()->getContent());
        self::assertSame('2031-05-07', substr((string) $this->connection()->fetchOne("SELECT datetime FROM ride WHERE title = 'Nur mit Datum'"), 0, 10));
    }

    public function testARideKeepsItsDate(): void
    {
        [$ride, $path] = $this->ride();

        self::assertSame(400, $this->api('POST', $path, $this->token(ApiScope::RideWrite), ['dateTime' => null]));
        self::assertSame('2031-03-28', substr((string) $this->column('SELECT datetime FROM ride WHERE id = ?', $ride->getId()), 0, 10));
    }

    public function testRideChangesAreLimitedPerAccount(): void
    {
        [$ride, $path] = $this->ride();
        $token = $this->token(ApiScope::RideWrite);
        $bucket = static::getContainer()->get('limiter.ride_change')->create('user-' . $this->user(self::USER)->getId());
        $bucket->consume($bucket->consume(0)->getLimit() - 1);

        self::assertSame(200, $this->api('POST', $path, $token, ['title' => 'Letzte Änderung']));
        self::assertSame(429, $this->api('POST', $path, $token, ['title' => 'Eine zu viel']));
        self::assertSame(429, $this->api('POST', $path . '/enabled', $token, ['enabled' => false]));
        self::assertSame('Letzte Änderung', $this->column('SELECT title FROM ride WHERE id = ?', $ride->getId()));
        self::assertTrue((bool) $this->column('SELECT enabled FROM ride WHERE id = ?', $ride->getId()));
    }

    public function testAUserTokenRespectsAModerationMadeInTheMeantime(): void
    {
        [$ride, $path] = $this->ride();
        $cycle = $this->em()->getRepository(CityCycle::class)->findOneBy([], ['id' => 'ASC']);
        self::assertInstanceOf(CityCycle::class, $cycle);
        $cyclePath = sprintf('/api/%s/cycles/%d', $cycle->getCity()->getMainSlugString(), $cycle->getId());
        $rideId = $ride->getId();
        $cycleId = $cycle->getId();
        $rideToken = $this->token(ApiScope::RideWrite);
        $cycleToken = $this->token(ApiScope::CycleWrite);
        $this->connection()->executeStatement('UPDATE ride SET enabled = false WHERE id = ?', [$rideId]);

        // Die Entscheidung faellt, nachdem die Anfrage ihre Tour geladen hat. Ein Zyklus wird
        // erst im Controller geladen, deshalb liegt er hier schon mit dem alten Stand bereit.
        $done = false;
        static::getContainer()->get('event_dispatcher')->addListener(KernelEvents::CONTROLLER_ARGUMENTS, function () use (&$done, $rideId, $cycleId): void {
            if (!$done) {
                $done = true;
                $this->em()->find(CityCycle::class, $cycleId);
                $this->connection()->executeStatement('UPDATE ride SET disabledbymoderation = true WHERE id = ?', [$rideId]);
                $this->connection()->executeStatement("UPDATE city_cycle SET disabledbymoderation = true, validuntil = '2026-01-31' WHERE id = ?", [$cycleId]);
            }
        }, -1000);

        self::assertSame(403, $this->api('POST', $path . '/enabled', $rideToken, ['enabled' => true]));
        self::assertFalse((bool) $this->column('SELECT enabled FROM ride WHERE id = ?', $rideId));

        $this->connection()->executeStatement('UPDATE city_cycle SET disabledbymoderation = false, validuntil = NULL WHERE id = ?', [$cycleId]);
        $done = false;
        self::assertSame(403, $this->api('POST', $cyclePath, $cycleToken, ['location' => 'Neuer Treffpunkt', 'validUntil' => null]));
        self::assertSame('2026-01-31', substr((string) $this->column('SELECT validuntil FROM city_cycle WHERE id = ?', $cycleId), 0, 10));

        $this->connection()->executeStatement('UPDATE city_cycle SET disabledbymoderation = false, validuntil = NULL WHERE id = ?', [$cycleId]);
        $done = false;
        self::assertSame(403, $this->api('DELETE', $cyclePath, $cycleToken));
        self::assertNull($this->column('SELECT disabledat FROM city_cycle WHERE id = ?', $cycleId));
    }
}
