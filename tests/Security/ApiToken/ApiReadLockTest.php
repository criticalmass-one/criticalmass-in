<?php declare(strict_types=1);

namespace Tests\Security\ApiToken;

use App\Entity\City;
use App\Entity\Photo;
use App\Entity\Post;
use App\Entity\Ride;
use App\Entity\RideEstimate;
use App\Entity\SocialNetworkProfile;
use App\Entity\Subride;
use App\Entity\Track;
use App\Entity\TrackPolyline;
use App\Enum\PolylineResolution;
use App\Enum\RideDisabledReasonEnum;
use App\Enum\RideTypeEnum;
use App\Security\ApiToken\ApiScope;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;

/**
 * Die Lesesperre der API, ein- und ausgeschaltet.
 */
final class ApiReadLockTest extends AbstractApiTokenTestCase
{
    private const string SERVICE_TOKEN = 'test-service-token';
    private const string RIDES = '/api/ride?centerLongitude=9.9937&centerLatitude=53.5511&radius=20&year=2031&month=3';

    protected function setUp(): void
    {
        parent::setUp();

        // Der Zaehler der Lesedrossel ueberdauert den Lauf (var/cache/test).
        static::getContainer()->get('limiter.api_read')->create('127.0.0.1')->reset();
    }

    /** @param array<string, string> $server */
    private function read(string $path, array $server = [], string $method = 'GET'): int
    {
        $this->client->request($method, $path, [], [], $server);

        return $this->client->getResponse()->getStatusCode();
    }

    private function service(string $path, string $token = self::SERVICE_TOKEN, string $method = 'GET'): int
    {
        return $this->read($path, ['HTTP_X_CRITICALMASS_TOKEN' => $token], $method);
    }

    private function assertTokenRequired(string $message = ''): void
    {
        $response = $this->client->getResponse();

        self::assertSame(401, $response->getStatusCode(), $message);
        self::assertSame('Bearer', $response->headers->get('WWW-Authenticate'), $message);
    }

    /** @param int $withContent so viele der Touren bekommen Foto, Track, Beitrag, Mini-Mass und Profil */
    private function addRides(int $number, int $withContent = 0): void
    {
        $city = $this->em()->getRepository(City::class)->findOneBy(['city' => 'Hamburg']);
        self::assertInstanceOf(City::class, $city);

        for ($i = 0; $i < $number; ++$i) {
            $ride = new Ride();
            $ride
                ->setCity($city)
                ->setTitle('Lesesperre ' . $i)
                ->setSlug('lesesperre-' . $i)
                ->setDateTime(new \DateTime('2031-03-28 18:00:00'))
                ->setLatitude(53.5511)
                ->setLongitude(9.9937);
            $this->em()->persist($ride);

            if ($i < $withContent) {
                $this->addContent($ride);
            }
        }

        $this->em()->flush();
        $this->em()->clear();
    }

    private function addContent(Ride $ride): void
    {
        $user = $this->user(self::USER);
        $dateTime = new \DateTime('2031-03-28 18:00:00');

        $photo = new Photo();
        $photo->setRide($ride)->setCity($ride->getCity())->setUser($user);
        $photo->setImageName('lesesperre.jpg');
        $photo->setLocation('Moorweide');
        $photo->setLatitude(53.5)->setLongitude(9.9);
        $this->em()->persist($photo);
        $this->em()->persist((new Post())->setRide($ride)->setUser($user)->setText('Lesesperre')->setDateTime($dateTime));
        $this->em()->persist((new Subride())->setRide($ride)->setTitle('Mini-Mass')->setDateTime($dateTime));
        $this->em()->persist((new SocialNetworkProfile())->setRide($ride)->setNetwork('homepage')->setIdentifier('https://example.com/')->setCreatedAt($dateTime));
        $track = new Track();
        $track->setRide($ride)->setUser($user)->setCreationDateTime($dateTime);
        $track->addTrackPolyline((new TrackPolyline())->setResolution(PolylineResolution::COARSE)->setPolyline('grob')->setNumPoints(2));
        $track->addTrackPolyline((new TrackPolyline())->setResolution(PolylineResolution::FINE)->setPolyline('fein')->setNumPoints(2));
        $this->em()->persist($track);
        $this->em()->persist((new RideEstimate())->setRide($ride)->setTrack($track)->setUser($user)->setEstimatedParticipants(10));
    }

    /** Zahl der Leseabfragen eines Aufrufs mit Dienst-Token. */
    private function countQueries(string $path): int
    {
        $this->em()->clear();

        /** @var DebugDataHolder $queries */
        $queries = static::getContainer()->get('doctrine.debug_data_holder');
        $queries->reset();

        self::assertSame(200, $this->service($path));

        return \count(array_filter(
            array_merge(...array_values($queries->getData())),
            static fn (array $query): bool => str_starts_with(ltrim((string) $query['sql']), 'SELECT'),
        ));
    }

    /** @return iterable<string, array{string}> */
    public static function appQueries(): iterable
    {
        yield 'aktuelle Fassung' => [self::RIDES . '&extended=true'];
        yield 'aeltere Fassung' => [self::RIDES];
    }

    #[DataProvider('appQueries')]
    public function testTheAppQueryStaysOpenWithTheLock(string $path): void
    {
        foreach ([false, true] as $enforced) {
            $this->boot($enforced);
            $this->addRides(12);

            self::assertSame(200, $this->read($path));
            $rides = $this->rides();
            self::assertCount(10, $rides, 'Standardlaenge');
            self::assertSame(str_contains($path, 'extended'), isset($rides[0]['city']));

            // Die Abfrage sortiert nicht: Welche zehn der gleichzeitigen Touren kommen, ist offen.
            $titles = array_column($rides, 'title');
            self::assertCount(10, array_unique($titles));
            self::assertSame([], preg_grep('/^Lesesperre \d+$/', $titles, PREG_GREP_INVERT));
            self::assertSame(200, $this->read($path, method: 'HEAD'));
        }
    }

    /** Der genaue Feldsatz, den die Critical-Maps-App liest (Ride.swift), samt Typen. */
    #[DataProvider('appQueries')]
    public function testWithTheLockTheAppQueryContainsOnlyTheFieldsOfTheApp(string $path): void
    {
        $this->boot(true);
        $this->addRides(1, 1);
        $ride = $this->em()->getRepository(Ride::class)->findOneBy(['slug' => 'lesesperre-0']);
        self::assertInstanceOf(Ride::class, $ride);
        $city = $ride->getCity();
        self::assertInstanceOf(City::class, $city);
        $ride
            ->setDescription('Beschreibung')
            ->setLocation('Moorweide')
            ->setEstimatedParticipants(100)
            ->setEstimatedDistance(12.5)
            ->setEstimatedDuration(1.5)
            ->setEnabled(false)
            ->setDisabledReason(RideDisabledReasonEnum::CANCELLED_WEATHER)
            ->setDisabledReasonMessage('Faellt aus')
            ->setRideType(RideTypeEnum::CRITICAL_MASS);
        $expected = [
            'id' => $ride->getId(),
            'slug' => 'lesesperre-0',
            'title' => 'Lesesperre 0',
            'description' => 'Beschreibung',
            'date_time' => $ride->getDateTime()?->getTimestamp(),
            'location' => 'Moorweide',
            'latitude' => 53.5511,
            'longitude' => 9.9937,
            'estimated_participants' => 100,
            'estimated_distance' => 12.5,
            'estimated_duration' => 1.5,
            'enabled' => false,
            'disabled_reason' => 'CANCELLED_WEATHER',
            'disabled_reason_message' => 'Faellt aus',
            'ride_type' => 'CRITICAL_MASS',
        ];

        if (str_contains($path, 'extended')) {
            $expected['city'] = ['id' => $city->getId(), 'name' => $city->getCity(), 'timezone' => $city->getTimezone()];
        }

        $this->em()->flush();
        $this->em()->clear();
        [, $granted] = $this->createApiToken([ApiScope::RideRead], [ApiScope::RideRead]);
        [, $pending] = $this->createApiToken([ApiScope::RideRead]);

        self::assertSame(200, $this->read($path));
        self::assertCount(1, $this->rides());
        ksort($expected);
        $public = $this->rides()[0];
        ksort($public);
        self::assertSame($expected, $public);

        $this->em()->clear();
        self::assertSame(200, $this->api('GET', $path, $pending));
        $public = $this->rides()[0];
        ksort($public);
        self::assertSame($expected, $public, 'Recht nicht freigegeben');

        $this->em()->clear();
        self::assertSame(200, $this->service($path));
        $full = $this->rides()[0];
        self::assertArrayHasKey('participations_number_yes', $full);
        self::assertSame(isset($expected['city']), isset($full['photos'], $full['city']['main_slug']));

        foreach (array_diff_key($expected, ['city' => null]) as $key => $value) {
            self::assertSame($value, $full[$key], $key);
        }

        $this->em()->clear();
        self::assertSame(200, $this->api('GET', $path, $granted));
        self::assertSame($full, $this->rides()[0]);
    }

    public function testWithoutTheLockTheAppQueryKeepsAllFields(): void
    {
        $this->addRides(1, 1);
        $path = self::RIDES . '&extended=true';

        self::assertSame(200, $this->read($path));
        $anonymous = $this->rides();
        self::assertArrayHasKey('participations_number_yes', $anonymous[0]);
        self::assertCount(1, $anonymous[0]['photos']);
        $this->em()->clear();
        self::assertSame(200, $this->service($path));
        self::assertSame($anonymous, $this->rides());
    }

    /** @return list<array<string, mixed>> */
    private function rides(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    /** @return list<string> alle GET-Adressen unter /api, die Platzhalter mit gueltigen Werten gefuellt */
    private function readPaths(): array
    {
        $paths = [];

        foreach (static::getContainer()->get('router')->getRouteCollection() as $route) {
            if (!str_starts_with($route->getPath(), '/api') || ([] !== $route->getMethods() && !\in_array('GET', $route->getMethods(), true))) {
                continue;
            }

            $paths[] = strtr($route->getPath(), ['{citySlug}' => 'hamburg', '{rideIdentifier}' => '2026-11-27', '{slug}' => 'moorweide', '{id}' => '1']);
        }

        return $paths;
    }

    public function testEveryReadRouteNeedsAToken(): void
    {
        $this->boot(true);
        $paths = $this->readPaths();
        self::assertGreaterThanOrEqual(24, \count($paths));

        foreach ($paths as $path) {
            self::assertStringNotContainsString('{', $path, 'Platzhalter im Test ergaenzen');

            $this->read($path);
            $this->assertTokenRequired($path);
            self::assertSame(['message', 'scope'], array_keys(json_decode((string) $this->client->getResponse()->getContent(), true)), $path);

            $this->read($path, method: 'HEAD');
            $this->assertTokenRequired('HEAD ' . $path);

            $this->read($path, ['HTTP_X_CRITICALMASS_TOKEN' => 'falsch']);
            $this->assertTokenRequired('falsches Dienst-Token ' . $path);
        }
    }

    public function testEveryReadRouteNeedsAGrantedScope(): void
    {
        $this->boot(true);
        [, $pending] = $this->createApiToken(ApiScope::cases());

        foreach ($this->readPaths() as $path) {
            self::assertSame(403, $this->api('GET', $path, $pending), $path);
        }
    }

    public function testTheServiceTokenReadsEverything(): void
    {
        $this->boot(true);

        foreach ($this->readPaths() as $path) {
            self::assertNotContains($this->service($path), [401, 403], $path);
        }
    }

    public function testWithoutTheLockNothingChangesForAnonymousReaders(): void
    {
        foreach (['/api/ride', '/api/ride?size=5', '/api/city', '/api/cycles', '/api/hamburg', '/api/hamburg/location', '/api/track', '/api/photo'] as $path) {
            self::assertSame(200, $this->read($path), $path);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function variants(): iterable
    {
        yield 'Tourliste ohne Parameter' => ['/api/ride'];
        yield 'laengere Liste' => [self::RIDES . '&size=11'];
        yield 'groesserer Umkreis' => [str_replace('radius=20', 'radius=21', self::RIDES)];
        yield 'zweiter Umkreis' => [self::RIDES . '&radius=20000'];
        yield 'Monat als Liste' => [str_replace('month=3', 'month[]=3', self::RIDES)];
        yield 'Jahr ohne Zeitfilter' => [str_replace('year=2031', 'year=1989', self::RIDES)];
        yield 'leerer Monat' => [str_replace('month=3', 'month=', self::RIDES)];
        yield '_format' => [self::RIDES . '&_format=json'];
        yield 'andere Adresse, gleiche Parameter' => [str_replace('/api/ride', '/api/city', self::RIDES)];
        yield 'Endung' => [str_replace('/api/ride', '/api/ride.json', self::RIDES)];
        yield 'Schraegstrich am Ende' => ['/api/city/'];
        yield 'kodierter Pfad' => ['/%61pi/%63ity'];
        yield 'unbekannte Stadt' => ['/api/gibt-es-nicht'];
    }

    #[DataProvider('variants')]
    public function testVariantsOfTheAppQueryNeedAToken(string $path): void
    {
        $this->boot(true);
        $this->read($path);

        $this->assertTokenRequired($path);
    }

    public function testAnEncodedPathStillServesTheAppQuery(): void
    {
        $this->boot(true);

        self::assertSame(200, $this->read(str_replace('/api/ride', '/api/r%69de', self::RIDES)));
    }

    public function testNoMethodOverrideReads(): void
    {
        $this->boot(true);

        self::assertSame(401, $this->read('/api/city', ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'OPTIONS']));
        self::assertNotSame(200, $this->read('/api/city', ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'GET'], 'POST'));
        self::assertNotSame(200, $this->read('/api/city?_method=GET', [], 'POST'));
        $status = $this->read('/api/city', ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'OPTIONS'], 'POST');
        self::assertSame('', (string) $this->client->getResponse()->getContent(), (string) $status);
    }

    public function testOptionsStaysAsItIs(): void
    {
        foreach ([false, true] as $enforced) {
            $this->boot($enforced);

            foreach (['/api/ride', '/api/city', '/api/hamburg/2026-11-27'] as $path) {
                self::assertSame(204, $this->read($path, method: 'OPTIONS'));
                self::assertFalse($this->client->getResponse()->headers->has('WWW-Authenticate'));
            }
        }
    }

    public function testASessionReplacesNoToken(): void
    {
        $this->boot(true);
        $this->client->loginUser($this->user(self::ADMIN), 'user');

        $this->read('/api/city');
        $this->assertTokenRequired();
        self::assertSame(200, $this->read(self::RIDES));
    }

    /** @return iterable<string, array{ApiScope, list<string>, string}> */
    public static function readScopes(): iterable
    {
        yield 'Touren' => [ApiScope::RideRead, ['/api/ride', '/api/ride?size=50', '/api/hamburg/current'], '/api/city'];
        yield 'Staedte' => [ApiScope::CityRead, ['/api/city', '/api/hamburg', '/api/hamburg/location'], '/api/cycles'];
        yield 'Zyklen' => [ApiScope::CycleRead, ['/api/cycles', '/api/hamburg/cycles'], '/api/ride'];
    }

    /** @param list<string> $granted */
    #[DataProvider('readScopes')]
    public function testAScopeOpensItsEndpointsOnly(ApiScope $scope, array $granted, string $other): void
    {
        $this->boot(true);
        [, $token] = $this->createApiToken([$scope], [$scope]);

        foreach ($granted as $path) {
            self::assertSame(200, $this->api('GET', $path, $token), $path);
        }

        self::assertSame(403, $this->api('GET', $other, $token));
        self::assertSame(200, $this->api('GET', self::RIDES, $token), 'die freie Abfrage geht mit jedem Token');
    }

    public function testAnInvalidTokenIsRejectedEvenForTheFreeQuery(): void
    {
        $this->boot(true);

        self::assertSame(401, $this->api('GET', self::RIDES, 'cm_' . str_repeat('0', 64)));
        self::assertStringStartsWith('Bearer', (string) $this->client->getResponse()->headers->get('WWW-Authenticate'));
    }

    public function testOnlyAVerifiedTokenGetsLongLists(): void
    {
        foreach ([false, true] as $enforced) {
            $this->boot($enforced);
            $this->addRides(1010);
            [, $granted] = $this->createApiToken([ApiScope::RideRead], [ApiScope::RideRead]);
            [, $pending] = $this->createApiToken([ApiScope::RideRead]);
            $path = '/api/ride?year=2031&month=3&size=10000';
            $count = fn (): int => \count(json_decode((string) $this->client->getResponse()->getContent(), true));

            foreach (['', '&extended=true'] as $extended) {
                self::assertSame(200, $this->api('GET', $path . $extended, $granted));
                self::assertGreaterThanOrEqual(1010, $count());
                self::assertSame(200, $this->service($path . $extended));
                self::assertGreaterThanOrEqual(1010, $count());
            }

            if ($enforced) {
                continue;
            }

            foreach ([['', 1000], ['&extended=true', 500]] as [$extended, $limit]) {
                $this->api('GET', $path . $extended, $pending);
                self::assertSame($limit, $count(), 'Recht nicht freigegeben');
                $this->service($path . $extended, 'falsch');
                self::assertSame($limit, $count(), 'falsches Dienst-Token');
                $this->read($path . $extended);
                self::assertSame($limit, $count(), 'ohne Token');
            }
        }
    }

    /** Lange Listen mit extended werden portionsweise ausgegeben: gleiche Touren, gleiche Reihenfolge. */
    public function testLongExtendedListsKeepOrderAndContent(): void
    {
        $this->boot(true);
        $this->addRides(520, 40);
        $path = '/api/ride?year=2031&month=3&extended=true&orderBy=id&orderDirection=desc&size=';

        self::assertSame(200, $this->service($path . '500'));
        $short = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame(200, $this->service($path . '5000'));
        $long = json_decode((string) $this->client->getResponse()->getContent(), true);

        self::assertGreaterThanOrEqual(520, \count($long));
        self::assertSame($short, \array_slice($long, 0, 500));
        $ids = array_column($long, 'id');
        self::assertCount(\count($long), array_unique($ids));
        rsort($ids);
        self::assertSame($ids, array_column($long, 'id'));

        $full = array_values(array_filter($long, static fn (array $ride): bool => 'Lesesperre 5' === $ride['title']));
        self::assertCount(1, $full);

        foreach (['photos', 'tracks', 'posts', 'subrides', 'social_network_profiles'] as $key) {
            self::assertCount(1, $full[0][$key], $key);
        }
    }

    public function testLongListsLoadTheirContentAtOnce(): void
    {
        $paths = [
            '/api/ride?year=2031&month=3&extended=true&size=5000',
            '/api/track?orderBy=id&orderDirection=desc&size=10000',
        ];
        $counts = [];

        foreach ([10, 40] as $withContent) {
            $this->boot(true);
            $this->addRides(520, $withContent);
            $counts[] = array_map($this->countQueries(...), $paths);
        }

        self::assertSame($counts[0], $counts[1], 'Die Zahl der Abfragen haengt nicht an der Zahl der Tracks und Fotos.');
        self::assertLessThan(60, $counts[1][0]);
        self::assertLessThan(10, $counts[1][1]);
    }

    public function testTheTrackListContainsAllPolylines(): void
    {
        $this->boot(true);
        $this->addRides(2, 2);

        self::assertSame(200, $this->service('/api/track?orderBy=id&orderDirection=desc&size=2'));
        $tracks = json_decode((string) $this->client->getResponse()->getContent(), true);

        self::assertCount(2, $tracks);
        self::assertSame(['grob', 'fein'], array_column($tracks[0]['track_polylines'], 'polyline'));
        self::assertArrayNotHasKey('ride_estimate', $tracks[0]);
    }

    public function testTheProfileListIsLongerWithAToken(): void
    {
        [, $token] = $this->createApiToken([ApiScope::SocialNetworkRead], [ApiScope::SocialNetworkRead]);
        $path = '/api/socialnetwork-profiles?size=20000';
        $size = fn (): int => json_decode((string) $this->client->getResponse()->getContent(), true)['meta']['size'];

        self::assertSame(200, $this->read($path));
        self::assertSame(1000, $size());
        self::assertSame(200, $this->api('GET', $path, $token));
        self::assertSame(10000, $size());
        self::assertSame(200, $this->service($path));
        self::assertSame(10000, $size());
    }

    public function testRestrictedRidesKeepTheirPhotos(): void
    {
        $this->boot(true);
        $this->addRides(1, 1);
        $ride = $this->em()->getRepository(Ride::class)->findOneBy(['slug' => 'lesesperre-0']);
        self::assertInstanceOf(Ride::class, $ride);
        $paths = ['/api/hamburg/lesesperre-0', self::RIDES . '&extended=true'];

        foreach ([false, true] as $restricted) {
            $ride = $this->em()->find(Ride::class, $ride->getId());
            $ride->setRestrictedPhotoAccess($restricted);
            $this->em()->flush();

            foreach ($paths as $path) {
                $this->em()->clear();
                self::assertSame(200, $this->service($path));
                $answer = json_decode((string) $this->client->getResponse()->getContent(), true);
                self::assertCount($restricted ? 0 : 1, ($answer[0] ?? $answer)['photos'], $path);
            }
        }
    }

    public function testTheLogOnlyCountsWhatTheLockWouldHit(): void
    {
        foreach ([false, true] as $enforced) {
            $this->boot($enforced);
            $this->connection()->executeStatement('DELETE FROM api_access_daily');

            $this->read(self::RIDES);
            $this->service('/api/city');
            $this->read('/api/city');
            $this->read('/api/ride');

            $rows = $this->connection()->fetchAllAssociative('SELECT route, SUM(hits) AS hits, SUM(missing_scope) AS missing FROM api_access_daily GROUP BY route ORDER BY route');
            self::assertSame(
                ['caldera_criticalmass_rest_city_list' => [2, 1], 'caldera_criticalmass_rest_ride_list' => [2, 1]],
                array_combine(array_column($rows, 'route'), array_map(static fn (array $row): array => [(int) $row['hits'], (int) $row['missing']], $rows)),
            );
        }
    }

    public function testTheMissingScopeIsLoggedPerToken(): void
    {
        $this->boot(true);
        [$apiToken, $token] = $this->createApiToken([ApiScope::RideRead], [ApiScope::RideRead]);

        foreach (['/api/ride', '/api/hamburg', '/api/cycles', self::RIDES] as $path) {
            $this->api('GET', $path, $token);
        }

        self::assertSame(
            [null, 'city:read', 'cycle:read', null],
            $this->connection()->fetchFirstColumn('SELECT missing_scope FROM api_access_log WHERE api_token_id = ? ORDER BY id', [$apiToken->getId()]),
        );
    }

    public function testTheDocumentationNamesTheTokens(): void
    {
        self::assertSame(200, $this->read('/api/doc.json'));
        $documentation = json_decode((string) $this->client->getResponse()->getContent(), true);

        self::assertSame(['ApiToken', 'ApiTokenQuery', 'ServiceToken'], array_keys($documentation['components']['securitySchemes']));

        foreach ($documentation['paths'] as $path => $operations) {
            foreach (array_intersect_key($operations, array_flip(['get', 'put', 'post', 'patch', 'delete'])) as $method => $operation) {
                $name = $method . ' ' . $path;
                self::assertArrayHasKey('401', $operation['responses'], $name);
                self::assertArrayHasKey('403', $operation['responses'], $name);
                self::assertMatchesRegularExpression('/Required scope: <code>[a-z]+:(read|write)<\/code>|Internal services only/', $operation['description'] ?? '', $name);
                self::assertSame(
                    match (true) {
                        str_contains($operation['description'], 'Internal services only') => [['ServiceToken' => []]],
                        'get /api/ride' === $name => [[], ['ApiToken' => []], ['ApiTokenQuery' => []], ['ServiceToken' => []]],
                        'get' === $method => [['ApiToken' => []], ['ApiTokenQuery' => []], ['ServiceToken' => []]],
                        default => null,
                    },
                    $operation['security'] ?? null,
                    $name,
                );
            }
        }

        self::assertStringContainsString('ride:read', $documentation['paths']['/api/ride']['get']['description']);
        self::assertSame(['type' => 'apiKey', 'name' => 'token', 'in' => 'query'], array_intersect_key($documentation['components']['securitySchemes']['ApiTokenQuery'], ['type' => 1, 'name' => 1, 'in' => 1]));
        self::assertSame([['ApiToken' => []], ['ServiceToken' => []]], $documentation['security']);
        self::assertStringContainsString('"security":[{},', (string) preg_replace('/\s+/', '', (string) $this->client->getResponse()->getContent()));
    }

    public function testNewScopesCanBeRequestedAndGranted(): void
    {
        $scopes = [ApiScope::RideRead, ApiScope::CityRead, ApiScope::CycleRead];
        [$apiToken] = $this->createApiToken($scopes);

        $this->client->loginUser($this->user(self::USER), 'user');
        $request = $this->client->request('GET', '/profile/api-tokens')->filter('form[name=api_token]')->text();
        $this->client->loginUser($this->user(self::ADMIN), 'user');
        $decision = $this->client->request('GET', '/moderation/api-tokens')->filter(sprintf('#api-token-%d', $apiToken->getId()))->text();

        foreach ($scopes as $scope) {
            self::assertStringContainsString($scope->label(), $request);
            self::assertStringContainsString($scope->label(), $decision);
        }
    }
}
