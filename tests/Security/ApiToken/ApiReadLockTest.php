<?php declare(strict_types=1);

namespace Tests\Security\ApiToken;

use App\Entity\City;
use App\Entity\Ride;
use App\Security\ApiToken\ApiScope;
use PHPUnit\Framework\Attributes\DataProvider;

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

    private function addRides(int $number): void
    {
        $city = $this->em()->getRepository(City::class)->findOneBy(['city' => 'Hamburg']);
        self::assertInstanceOf(City::class, $city);

        for ($i = 0; $i < $number; ++$i) {
            $this->em()->persist((new Ride())
                ->setCity($city)
                ->setTitle('Lesesperre ' . $i)
                ->setSlug('lesesperre-' . $i)
                ->setDateTime(new \DateTime('2031-03-28 18:00:00'))
                ->setLatitude(53.5511)
                ->setLongitude(9.9937));
        }

        $this->em()->flush();
        $this->em()->clear();
    }

    /** @return iterable<string, array{string}> */
    public static function appQueries(): iterable
    {
        yield 'aktuelle Fassung' => [self::RIDES . '&extended=true'];
        yield 'aeltere Fassung' => [self::RIDES];
    }

    #[DataProvider('appQueries')]
    public function testTheAppQueryAnswersTheSameWithAndWithoutTheLock(string $path): void
    {
        $answers = [];

        foreach ([false, true] as $enforced) {
            $this->boot($enforced);
            $this->addRides(12);

            self::assertSame(200, $this->read($path));
            $rides = json_decode((string) $this->client->getResponse()->getContent(), true);
            self::assertCount(10, $rides, 'Standardlaenge');
            self::assertSame(str_contains($path, 'extended'), isset($rides[0]['city']));

            foreach (['title', 'date_time', 'latitude', 'longitude', 'enabled'] as $key) {
                self::assertArrayHasKey($key, $rides[0]);
            }

            $answers[] = array_map(array_keys(...), $rides);
            self::assertSame(200, $this->read($path, method: 'HEAD'));
        }

        self::assertSame($answers[0], $answers[1]);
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
        $this->addRides(520);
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

        self::assertSame(['ApiToken', 'ServiceToken'], array_keys($documentation['components']['securitySchemes']));
        self::assertArrayHasKey('401', $documentation['paths']['/api/ride']['get']['responses']);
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
