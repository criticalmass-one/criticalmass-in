<?php declare(strict_types=1);

namespace Tests\Criticalmass\OpenStreetMap;

use App\Criticalmass\OpenStreetMap\NominatimCityBridge\NominatimCityBridge;
use App\Entity\City;
use App\Entity\Region;
use App\Factory\City\CityFactory;
use App\Factory\City\CityFactoryInterface;
use App\Repository\RegionRepository;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * Was criticalmass.in nach draussen schickt, wenn jemand einen unbekannten
 * Pfad aufruft.
 *
 * Die Route /{citySlug} faengt **jeden** unbekannten Pfad ab und fragt
 * Nominatim, ob es dazu eine Stadt gibt. Am 12.09.2026 klapperte ein Crawler
 * Karriereseiten ab -- /work-here, /work-for-us, /positions -- und
 * criticalmass.in reichte jede dieser Erfindungen an OpenStreetMap weiter.
 * Von dort kam ein 429, und weil die Ausnahme niemand auffing, wurde aus der
 * Abfuhr eines fremden Dienstes ein Serverfehler auf unserer Seite.
 *
 * Die Tests bewachen beide Seiten davon: dass eine Abfuhr die Seite nicht
 * mehr umwirft, und dass wir gar nicht erst so viel fragen.
 */
class NominatimCityBridgeTest extends TestCase
{
    /** @var array{list<string>, list<string>}|null womit nach der Region gesucht wurde */
    private ?array $askedAddress = null;

    private function bruecke(MockHttpClient $client, int $kontingent = 60, ?ArrayAdapter $cache = null, ?RateLimiterFactory $limiter = null, ?RateLimiterFactory $clientLimiter = null, ?RequestStack $requestStack = null, ?CityFactoryInterface $cityFactory = null): NominatimCityBridge
    {
        $region = new Region();
        $region->setName('Hamburg');

        $repository = $this->createMock(RegionRepository::class);
        $repository->method('findForAddress')->willReturnCallback(function (array $stateNames, array $countryNames) use ($region): ?Region {
            $this->askedAddress = [$stateNames, $countryNames];

            return in_array('Hamburg', $stateNames, true) ? $region : null;
        });

        $doctrine = $this->createMock(ManagerRegistry::class);
        $doctrine->method('getRepository')->willReturn($repository);

        $stadt = new City();
        $stadt->setCity('Hamburg');

        $factory = $this->createMock(CityFactoryInterface::class);
        foreach (['withLatitude', 'withLongitude', 'withName', 'withTitle', 'withRegion'] as $methode) {
            $factory->method($methode)->willReturnSelf();
        }
        $factory->method('build')->willReturn($stadt);

        return new NominatimCityBridge(
            $doctrine,
            $cityFactory ?? $factory,
            $client,
            $cache ?? new ArrayAdapter(),
            $limiter ?? new RateLimiterFactory(
                ['id' => 'nominatim', 'policy' => 'token_bucket', 'limit' => $kontingent, 'rate' => ['interval' => '1 second', 'amount' => 1]],
                new InMemoryStorage()
            ),
            new NullLogger(),
            $clientLimiter,
            $requestStack,
        );
    }

    private function treffer(): MockResponse
    {
        return new MockResponse(json_encode([[
            'lat' => '53.5503',
            'lon' => '9.9920',
            'address' => ['city' => 'Hamburg', 'state' => 'Hamburg'],
        ]]), ['http_code' => 200]);
    }

    private function leer(): MockResponse
    {
        return new MockResponse('[]', ['http_code' => 200]);
    }

    public function testAKnownCityIsStillLookedUp(): void
    {
        $bruecke = $this->bruecke(new MockHttpClient([$this->treffer()]));

        self::assertInstanceOf(City::class, $bruecke->lookupCity('hamburg'));
    }

    /**
     * Der Fall aus dem Protokoll: Nominatim weist uns ab.
     */
    public function testARefusalFromNominatimDoesNotBreakThePage(): void
    {
        $bruecke = $this->bruecke(new MockHttpClient([new MockResponse('', ['http_code' => 429])]));

        self::assertNull($bruecke->lookupCity('work-here'));
    }

    public function testAServerErrorAtNominatimDoesNotBreakThePage(): void
    {
        $bruecke = $this->bruecke(new MockHttpClient([new MockResponse('', ['http_code' => 503])]));

        self::assertNull($bruecke->lookupCity('positions'));
    }

    public function testATransportFailureDoesNotBreakThePage(): void
    {
        $bruecke = $this->bruecke(new MockHttpClient([
            new MockResponse(['', ''], ['error' => 'Connection timed out']),
        ]));

        self::assertNull($bruecke->lookupCity('work-for-us'));
    }

    /**
     * Zweimal derselbe Pfad, einmal gefragt.
     */
    public function testTheSameCityIsOnlyAskedOnce(): void
    {
        $client = new MockHttpClient([$this->treffer(), $this->treffer()]);
        $bruecke = $this->bruecke($client);

        $bruecke->lookupCity('hamburg');
        $bruecke->lookupCity('hamburg');

        self::assertSame(1, $client->getRequestsCount());
    }

    /**
     * Und das gilt gerade fuer die leeren Antworten -- die kommen von den
     * unsinnigen Pfaden, und genau die wiederholen sich.
     */
    public function testAnEmptyAnswerIsRememberedToo(): void
    {
        $client = new MockHttpClient([$this->leer(), $this->leer()]);
        $bruecke = $this->bruecke($client);

        self::assertNull($bruecke->lookupCity('work-here'));
        self::assertNull($bruecke->lookupCity('work-here'));

        self::assertSame(1, $client->getRequestsCount());
    }

    /**
     * Eine Abfuhr ist keine Antwort: Nach einem 429 muss dieselbe Stadt beim
     * naechsten Mal wieder gefragt werden, statt eine Woche lang als
     * unbekannt zu gelten.
     */
    public function testARefusalIsNotRemembered(): void
    {
        $client = new MockHttpClient([new MockResponse('', ['http_code' => 429]), $this->treffer()]);
        $bruecke = $this->bruecke($client);

        self::assertNull($bruecke->lookupCity('hamburg'));
        self::assertInstanceOf(City::class, $bruecke->lookupCity('hamburg'));

        self::assertSame(2, $client->getRequestsCount());
    }

    public function testATransportFailureIsNotRemembered(): void
    {
        $client = new MockHttpClient([
            new MockResponse(['', ''], ['error' => 'Connection timed out']),
            $this->treffer(),
        ]);
        $bruecke = $this->bruecke($client);

        self::assertNull($bruecke->lookupCity('hamburg'));
        self::assertInstanceOf(City::class, $bruecke->lookupCity('hamburg'));
    }

    /**
     * Ist das eigene Kontingent leer, wurde gar nicht gefragt -- auch das
     * darf nicht als "keine Stadt" haengen bleiben.
     */
    public function testAnExhaustedBudgetIsNotRemembered(): void
    {
        $client = new MockHttpClient([$this->treffer(), $this->treffer()]);
        $cache = new ArrayAdapter();
        $limiter = new RateLimiterFactory(
            ['id' => 'nominatim', 'policy' => 'token_bucket', 'limit' => 1, 'rate' => ['interval' => '1 hour', 'amount' => 1]],
            new InMemoryStorage()
        );

        $bruecke = $this->bruecke($client, cache: $cache, limiter: $limiter);
        self::assertInstanceOf(City::class, $bruecke->lookupCity('bremen'));
        self::assertNull($bruecke->lookupCity('hamburg'), 'Kontingent erschoepft, nicht gefragt.');

        // Mit frischem Kontingent, aber demselben Zwischenspeicher: Hamburg
        // muss wieder gefragt werden.
        $bruecke = $this->bruecke($client, cache: $cache);
        self::assertInstanceOf(City::class, $bruecke->lookupCity('hamburg'));
        self::assertSame(2, $client->getRequestsCount());
    }

    /**
     * Der Kern: Ist unser eigenes Kontingent erschoepft, geht gar nichts mehr
     * hinaus. Nicht, um uns zu schuetzen -- um OpenStreetMap vor uns zu
     * schuetzen.
     */
    public function testAnExhaustedBudgetStopsUsFromAskingAtAll(): void
    {
        $client = new MockHttpClient([$this->treffer(), $this->treffer(), $this->treffer()]);
        $bruecke = $this->bruecke($client, kontingent: 2);

        self::assertInstanceOf(City::class, $bruecke->lookupCity('hamburg'));
        self::assertInstanceOf(City::class, $bruecke->lookupCity('bremen'));
        self::assertNull($bruecke->lookupCity('luebeck'), 'Die dritte Anfrage unterbleibt.');

        self::assertSame(2, $client->getRequestsCount());
    }

    /**
     * Nominatim verlangt eine Kennung, unter der man erreichbar ist -- eine
     * blosse Versionsnummer erfuellt das nicht.
     *
     * Hier faengt eine Rueckruffunktion die Anfrage ab, statt eine fertige
     * Antwort zu liefern: Nur so kommt man an die abgeschickten Kopfzeilen.
     */
    public function testWeIdentifyOurselvesToNominatim(): void
    {
        $gesehen = [];

        $client = new MockHttpClient(static function (string $methode, string $url, array $optionen) use (&$gesehen): MockResponse {
            $gesehen = ['methode' => $methode, 'url' => $url, 'kopfzeilen' => $optionen['headers'] ?? []];

            return new MockResponse('[]', ['http_code' => 200]);
        });

        $this->bruecke($client)->lookupCity('hamburg');

        $kennung = implode(' ', array_filter(
            $gesehen['kopfzeilen'],
            static fn (string $zeile): bool => str_starts_with(strtolower($zeile), 'user-agent:')
        ));

        self::assertStringContainsString('criticalmass.in', $kennung);
        self::assertStringContainsString('https://', $kennung, 'Ohne Kontaktadresse ist die Kennung wertlos.');
        self::assertStringContainsString('city=hamburg', $gesehen['url']);
    }

    private function besucher(string $ip): RequestStack
    {
        $stack = new RequestStack();
        $stack->push(Request::create('/irgendwas', 'GET', server: ['REMOTE_ADDR' => $ip]));

        return $stack;
    }

    private function jeBesucher(int $limit): RateLimiterFactory
    {
        return new RateLimiterFactory(
            ['id' => 'nominatim_client', 'policy' => 'sliding_window', 'limit' => $limit, 'interval' => '1 hour'],
            new InMemoryStorage()
        );
    }

    /**
     * Fund G12: Ein einzelner Besucher mit Zufallspfaden leerte den globalen
     * Eimer fuer alle. Jetzt ist vorher sein eigenes Kontingent erschoepft.
     */
    public function testOneVisitorCannotDrainTheSharedBudget(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse('[]', ['http_code' => 200]));
        $global = new RateLimiterFactory(
            ['id' => 'nominatim', 'policy' => 'token_bucket', 'limit' => 60, 'rate' => ['interval' => '1 hour', 'amount' => 1]],
            new InMemoryStorage()
        );
        $jeBesucher = $this->jeBesucher(3);

        $crawler = $this->bruecke($client, limiter: $global, clientLimiter: $jeBesucher, requestStack: $this->besucher('2001:db8:1:2::1'));

        foreach (['aaaa', 'bbbb', 'cccc', 'dddd', 'eeee', 'ffff'] as $pfad) {
            $crawler->lookupCity($pfad);
        }

        self::assertSame(3, $client->getRequestsCount(), 'Nach drei Anfragen ist das Kontingent des Besuchers leer.');

        // Eine andere Adresse aus demselben /64 ist derselbe Besucher (Fund G18).
        $nachbar = $this->bruecke($client, limiter: $global, clientLimiter: $jeBesucher, requestStack: $this->besucher('2001:db8:1:2::ffff'));
        $nachbar->lookupCity('gggg');
        self::assertSame(3, $client->getRequestsCount());

        // Ein anderer Besucher fragt weiter.
        $anderer = $this->bruecke($client, limiter: $global, clientLimiter: $jeBesucher, requestStack: $this->besucher('198.51.100.4'));
        $anderer->lookupCity('hamburg');
        self::assertSame(4, $client->getRequestsCount());
    }

    /**
     * Scannerpfade, Ziffern und Unsinn gehen gar nicht erst hinaus.
     */
    public function testPathsThatAreNoPlaceNamesAreNotLookedUp(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse('[]', ['http_code' => 200]));
        $bruecke = $this->bruecke($client);

        foreach (['wp-admin', 'phpmyadmin', 'backup2024', '12345', 'a', str_repeat('x', 61), 'cgi-bin', '%3Cscript%3E', 'eins zwei drei vier fuenf sechs'] as $pfad) {
            self::assertNull($bruecke->lookupCity($pfad), $pfad);
        }

        self::assertSame(0, $client->getRequestsCount());
    }

    /**
     * Schreibvarianten desselben Namens teilen sich einen Eintrag.
     */
    public function testSpellingVariantsShareOneLookup(): void
    {
        $client = new MockHttpClient([$this->treffer(), $this->treffer()]);
        $bruecke = $this->bruecke($client);

        self::assertInstanceOf(City::class, $bruecke->lookupCity('Hamburg'));
        self::assertInstanceOf(City::class, $bruecke->lookupCity('hamburg-'));
        self::assertInstanceOf(City::class, $bruecke->lookupCity('HAMBURG'));

        self::assertSame(1, $client->getRequestsCount());
    }

    public function testRealPlaceNamesStillPass(): void
    {
        self::assertSame('frankfurt am main', NominatimCityBridge::normalisieren('frankfurt-am-main'));
        self::assertSame('são paulo', NominatimCityBridge::normalisieren('São_Paulo'));
        self::assertSame("l'aquila", NominatimCityBridge::normalisieren("l'aquila"));
        self::assertSame('münchen', NominatimCityBridge::normalisieren('münchen'));
    }

    /**
     * Antworten in der Form, die Nominatim am 29.12.2026 gab: Stadtstaaten stehen ohne
     * "state" da, Stadtteile nennen zusaetzlich ihre Stadt.
     *
     * @param array<string, string> $address
     */
    #[DataProvider('cityStateAnswers')]
    public function testCityStatesAndTheirDistrictsAreFound(string $type, array $address, string $expectedName): void
    {
        $client = new MockHttpClient([new MockResponse(json_encode([[
            'lat' => '53.55',
            'lon' => '9.93',
            'addresstype' => $type,
            'address' => $address + ['city' => 'Hamburg', 'ISO3166-2-lvl4' => 'DE-HH', 'country' => 'Deutschland'],
        ]]))]);

        $city = $this->bruecke($client, cityFactory: new CityFactory())->lookupCity('irgendwo');

        self::assertSame($expectedName, $city?->getCity());
        self::assertSame('Critical Mass ' . $expectedName, $city->getTitle());
        self::assertSame('Hamburg', $city->getRegion()?->getName());
    }

    /** @return iterable<string, array{string, array<string, string>, string}> */
    public static function cityStateAnswers(): iterable
    {
        yield 'Stadtstaat' => ['city', [], 'Hamburg'];
        yield 'Bezirk' => ['city_district', ['city_district' => 'Altona'], 'Altona'];
        yield 'Stadtteil' => ['suburb', ['suburb' => 'Ottensen', 'city_district' => 'Altona'], 'Ottensen'];
    }

    /** Ohne "state" und ohne Kennung der obersten Ebene ist der Stadtname keine Region. */
    public function testACityIsNotTakenForItsOwnRegion(): void
    {
        $client = new MockHttpClient([new MockResponse(json_encode([[
            'lat' => '38.7',
            'lon' => '-9.1',
            'addresstype' => 'city',
            'address' => ['city' => 'Hamburg', 'ISO3166-2-lvl6' => 'PT-11'],
        ]]))]);

        $city = $this->bruecke($client, cityFactory: new CityFactory())->lookupCity('irgendwo');

        self::assertSame('Hamburg', $city?->getCity());
        self::assertNull($city->getRegion());
    }

    /**
     * Antworten von Nominatim vom 30.12.2026 (#923): Wo die Region fehlt oder anders heisst,
     * bleibt die Stadt trotzdem erhalten.
     *
     * @param array<string, string> $address
     * @param list<string> $stateNames
     * @param list<string> $countryNames
     */
    #[DataProvider('addressesOutsideGermany')]
    public function testTheRegionIsLookedUpWithinTheCountry(array $address, array $stateNames, array $countryNames): void
    {
        $client = new MockHttpClient([new MockResponse(json_encode([['lat' => '40.6', 'lon' => '-8.6', 'addresstype' => 'city', 'address' => $address]]))]);

        $city = $this->bruecke($client, cityFactory: new CityFactory())->lookupCity('irgendwo');

        self::assertSame($address['city'], $city?->getCity());
        self::assertSame(40.6, $city->getLatitude());
        self::assertNull($city->getRegion());
        self::assertSame([$stateNames, $countryNames], $this->askedAddress);
    }

    /** @return iterable<string, array{array<string, string>, list<string>, list<string>}> */
    public static function addressesOutsideGermany(): iterable
    {
        yield 'Distrikt statt Region' => [['city' => 'Aveiro', 'county' => 'Aveiro', 'ISO3166-2-lvl6' => 'PT-01', 'country' => 'Portugal', 'country_code' => 'pt'], [], ['Portugal']];
        yield 'nur das Land' => [['city' => 'Singapore', 'country' => 'Singapore', 'country_code' => 'sg'], [], ['Singapore']];
        yield 'Territorium' => [['city' => 'Canberra', 'territory' => 'Australian Capital Territory', 'ISO3166-2-lvl4' => 'AU-ACT', 'country_code' => 'au'], ['Canberra', 'Australian Capital Territory'], ['Australia']];
        yield 'Region' => [['city' => 'Dublin', 'region' => 'Leinster', 'ISO3166-2-lvl5' => 'IE-L', 'country_code' => 'ie'], ['Leinster'], ['Ireland']];
        yield 'anderer Landesname im Verzeichnis' => [['city' => 'Kraków', 'state' => 'województwo małopolskie', 'country_code' => 'pl'], ['województwo małopolskie'], ['Polska']];
        yield 'ohne Land' => [['city' => 'Aveiro'], [], []];
    }
}
