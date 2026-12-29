<?php declare(strict_types=1);

namespace Tests\Criticalmass\PlaceSuggest;

use App\Criticalmass\PlaceSuggest\PhotonPlaceSuggester;
use App\Criticalmass\PlaceSuggest\PlaceQuery;
use App\Criticalmass\PlaceSuggest\PlaceSuggesterInterface;
use App\Criticalmass\PlaceSuggest\PlaceSuggestException;
use App\Criticalmass\PlaceSuggest\PlaceSuggestion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\AbstractLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\PruneableInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Der Client vor Photon, gegen nachgestellte Antworten. Die beiden Dateien unter
 * `Fixtures/` sind echte Antworten von photon.komoot.io vom 28.12.2026.
 */
class PhotonPlaceSuggesterTest extends TestCase
{
    private const string URL = 'https://photon.example/api/';
    private const string SECRET = 'geheim';

    /** Was in keinem Log-Eintrag und keiner Ausnahme stehen darf: Suchbegriff, Mitte und Adresse. */
    private const array SECRETS = ['Goslar', 'goslar', '51.9', '10.4', 'photon', 'example', 'q='];

    /** @var list<array{level: string, message: string, context: array<mixed>}> */
    private array $logs = [];

    private ArrayAdapter $cache;

    protected function setUp(): void
    {
        $this->logs = [];
        $this->cache = new ArrayAdapter();
    }

    public function testPhotonIsAskedWithTheRoundedCenterAndAShortDeadline(): void
    {
        $requests = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = [$method, $url, $options];

            return $this->fixture('photon-goslar.json');
        });

        $places = $this->suggester($http)->suggest($this->query('Goslar', 51.906123, 10.428765));

        $this->assertCount(1, $requests);
        [$method, $url, $options] = $requests[0];

        $this->assertSame('GET', $method);
        $this->assertStringStartsWith(self::URL . '?', $url);
        parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
        // Die Mitte der Karte geht nur auf rund einen Kilometer genau hinaus.
        $this->assertSame(['q' => 'Goslar', 'limit' => '10', 'lang' => 'de', 'lat' => '51.91', 'lon' => '10.43'], $query);
        $this->assertStringNotContainsString('51.906', $url);
        $this->assertStringNotContainsString('10.428', $url);

        $this->assertSame(PhotonPlaceSuggester::DEADLINE_SECONDS, (float) $options['max_duration']);
        $this->assertSame(PhotonPlaceSuggester::DEADLINE_SECONDS, (float) $options['timeout']);
        $this->assertLessThanOrEqual(3.0, PhotonPlaceSuggester::DEADLINE_SECONDS);
        $this->assertSame(0, $options['max_redirects']);
        $this->assertContains('Accept-Encoding: identity', $options['headers']);

        // Fünf Treffer bei Photon; die drei Bahnsteige am Lindenplan lesen sich gleich und fallen zusammen.
        $this->assertSame([
            ['label' => 'Goslar', 'detail' => 'Landkreis Goslar, Deutschland', 'lat' => 51.905994, 'lon' => 10.426628, 'bounds' => [51.843985, 52.005995, 10.3159, 10.65119]],
            ['label' => 'Goslar', 'detail' => 'Lindenplan, 38640 Goslar, Landkreis Goslar, Deutschland', 'lat' => 51.911729, 'lon' => 10.420725],
            ['label' => 'Goslar', 'detail' => 'Hildesheimer Straße, 38640 Goslar, Landkreis Goslar, Deutschland', 'lat' => 51.911747, 'lon' => 10.420846],
        ], $this->rows($places));
        $this->assertSame([], $this->logs);
    }

    public function testWithoutACenterNoneIsSent(): void
    {
        $urls = [];
        $http = new MockHttpClient(function (string $method, string $url) use (&$urls): MockResponse {
            $urls[] = $url;

            return $this->fixture('photon-am-sande.json');
        });

        $places = $this->suggester($http)->suggest($this->query('Lüneburg Am Sande'));

        parse_str((string) parse_url($urls[0], \PHP_URL_QUERY), $query);
        $this->assertSame(['q' => 'Lüneburg Am Sande', 'limit' => '10', 'lang' => 'de'], $query);

        // Derselbe Platz steht bei Photon dreimal: zweimal als derselbe Weg, einmal als Fußgängerzone.
        $this->assertSame([
            ['label' => 'Am Sande', 'detail' => '21335 Lüneburg, Landkreis Lüneburg, Deutschland', 'lat' => 53.247648, 'lon' => 10.410937, 'bounds' => [53.247109, 53.248169, 10.408328, 10.412045]],
        ], $this->rows($places));
    }

    public function testAddressesWithoutANameAreLabelledByStreetAndNumber(): void
    {
        $places = $this->suggest([
            $this->feature(['street' => 'Am Sande', 'housenumber' => '1', 'postcode' => '21335', 'city' => 'Lüneburg', 'country' => 'Deutschland']),
            // Ein Stadtstaat: Ort, Land und Name sind dasselbe Wort.
            $this->feature(['name' => 'Hamburg', 'city' => 'Hamburg', 'state' => 'Hamburg', 'country' => 'Deutschland'], 10.0, 53.55),
            // Ohne Kreis steht das Bundesland da.
            $this->feature(['name' => 'Neustadt', 'state' => 'Sachsen', 'country' => 'Deutschland'], 14.2, 51.0),
            // Mit Namen steht die Anschrift in der zweiten Zeile.
            $this->feature(['name' => 'Rathaus', 'street' => 'Am Markt', 'housenumber' => '1', 'postcode' => '21335', 'city' => 'Lüneburg'], 10.4, 53.2),
            $this->feature(['name' => 'Nirgendwo'], 11.0, 50.0),
        ]);

        $this->assertSame([
            ['Am Sande 1', '21335 Lüneburg, Deutschland'],
            ['Hamburg', 'Deutschland'],
            ['Neustadt', 'Sachsen, Deutschland'],
            ['Rathaus', 'Am Markt 1, 21335 Lüneburg'],
            ['Nirgendwo', ''],
        ], array_map(static fn (PlaceSuggestion $place): array => [$place->label, $place->detail], $places));
    }

    public function testNothingFromTheServiceIsTakenUnchecked(): void
    {
        $long = str_repeat('Ä', 500);

        $places = $this->suggest([
            'kein Treffer',
            ['type' => 'Feature'],
            $this->feature(['city' => 'Ohne Namen und Straße']),
            $this->feature(['name' => ['Goslar']]),
            $this->feature(['name' => 'Null-Insel'], 0.0, 0.0),
            $this->feature(['name' => 'Jenseits'], 10.0, 91.0),
            $this->feature(['name' => 'Text statt Zahl'], '10.4', '51.9'),
            ['type' => 'Feature', 'properties' => ['name' => 'Linie'], 'geometry' => ['type' => 'LineString', 'coordinates' => [[10.4, 51.9], [10.5, 51.9]]]],
            // Brauchbar, aber mit allem, was nicht in eine Zeile Text gehört.
            $this->feature([
                'name' => "  <script>alert(1)</script>\u{202E}\n\tGoslar\u{0000}  ",
                'city' => $long,
                'country' => "Deutsch\r\nland",
                'extent' => [10.3, 52.0, 10.6, 'süd'],
            ], 10.4266284123, 51.9059936123),
            $this->feature(['name' => 'Verdrehte Fläche', 'extent' => [10.6, 51.8, 10.3, 52.0]], 10.5, 51.9),
            $this->feature(['name' => 'Fläche außerhalb', 'extent' => [10.3, 95.0, 10.6, 51.8]], 10.5, 51.8),
            $this->feature(['name' => 'Datumsgrenze', 'extent' => [179.0, -16.0, -179.0, -17.0]], 179.5, -16.5),
            $this->feature(['name' => $long], 10.7, 51.7),
        ]);

        $this->assertCount(5, $places);

        $first = $places[0];
        // Reiner Text: Was wie HTML aussieht, bleibt Text und wird als Text eingesetzt.
        $this->assertSame('<script>alert(1)</script> Goslar', $first->label);
        $this->assertSame(PhotonPlaceSuggester::DETAIL_MAX_LENGTH, mb_strlen($first->detail));
        $this->assertStringEndsWith('…', $first->detail);
        $this->assertSame(51.905994, $first->latitude);
        $this->assertSame(10.426628, $first->longitude);
        $this->assertNull($first->bounds);

        foreach ($places as $place) {
            $this->assertDoesNotMatchRegularExpression('/[\p{Cc}\p{Cf}]/u', $place->label . $place->detail);
            $this->assertLessThanOrEqual(PhotonPlaceSuggester::LABEL_MAX_LENGTH, mb_strlen($place->label));
            $this->assertNull($place->bounds, $place->label);
        }

        $this->assertSame(['Verdrehte Fläche', 'Fläche außerhalb', 'Datumsgrenze'], array_map(static fn (PlaceSuggestion $place): string => $place->label, array_slice($places, 1, 3)));
        $this->assertSame(PhotonPlaceSuggester::LABEL_MAX_LENGTH, mb_strlen($places[4]->label));
    }

    public function testAreasAcrossTheDateLineComeWithoutBounds(): void
    {
        // So meldet Photon Fidschi, Russland und die USA: nicht mit West > Ost, sondern als
        // ganze Erdbreite. Die Karte zeigte damit einen Streifen um die Länge 0.
        $places = $this->suggest([
            $this->feature(['name' => 'Fidschi', 'extent' => [-180.0, -12.2613866, 180.0, -21.9434274]], 179.0122737, -18.1239696),
            $this->feature(['name' => 'Russland', 'extent' => [-180, 82.0586232, 180, 41.1850968]], 97.7453061, 64.6863136),
            $this->feature(['name' => 'Mehr als eine halbe Erde', 'extent' => [-90.5, 10.0, 90.0, -10.0]], 0.5, 0.5),
            // Große Länder diesseits der Grenze behalten ihre Ausdehnung.
            $this->feature(['name' => 'Halbe Erde', 'extent' => [-90.0, 10.0, 90.0, -10.0]], 0.5, 0.5),
            $this->feature(['name' => 'Kanada', 'extent' => [-141.00275, 83.6341, -52.3231981, 41.6765556]], -107.991707, 61.0666922),
        ]);

        $this->assertSame(['Fidschi', 'Russland', 'Mehr als eine halbe Erde', 'Halbe Erde', 'Kanada'], array_map(static fn (PlaceSuggestion $place): string => $place->label, $places));
        $this->assertNull($places[0]->bounds);
        $this->assertNull($places[1]->bounds);
        $this->assertNull($places[2]->bounds);
        $this->assertSame([-10.0, 10.0, -90.0, 90.0], $places[3]->bounds);
        $this->assertSame([41.676556, 83.6341, -141.00275, -52.323198], $places[4]->bounds);
        $this->assertSame(179.012274, $places[0]->longitude);
    }

    public function testThereAreNeverMoreThanFivePlaces(): void
    {
        $features = [];

        for ($i = 0; $i < 30; ++$i) {
            $features[] = $this->feature(['name' => 'Ort ' . $i], 10.0 + $i / 100, 51.0);
        }

        $places = $this->suggest($features);

        $this->assertCount(PlaceSuggesterInterface::MAX_PLACES, $places);
        $this->assertSame('Ort 4', $places[4]->label);
    }

    public function testNoHitsAreAnAnswerToo(): void
    {
        $this->assertSame([], $this->suggest([]));
        $this->assertSame([], $this->logs);
    }

    public function testTheSameQuestionIsNotAskedTwiceWithinTheCacheTime(): void
    {
        $calls = 0;
        $http = new MockHttpClient(function () use (&$calls): MockResponse {
            ++$calls;

            return $this->fixture('photon-goslar.json');
        });
        $suggester = $this->suggester($http);

        $first = $suggester->suggest($this->query('Goslar', 51.9061, 10.4291));
        // Andere Schreibweise, dieselbe gerundete Mitte.
        $second = $suggester->suggest($this->query('  goslar ', 51.9099, 10.4312));

        $this->assertSame(1, $calls);
        $this->assertEquals($first, $second);

        $suggester->suggest($this->query('Goslar', 52.5, 13.4));
        $suggester->suggest($this->query('Goslar'));
        $this->assertSame(3, $calls);

        // Weder Schlüssel noch sonst ein Name im Zwischenspeicher nennt den Suchbegriff.
        $keys = array_keys($this->cache->getValues());
        $this->assertCount(3, $keys);

        foreach ($keys as $key) {
            $this->assertMatchesRegularExpression('/^place\.[0-9a-f]{64}$/', $key);
        }

        // Der Schlüssel hängt am Geheimnis der Anwendung: Ohne es lässt er sich nicht nachrechnen.
        $this->assertNotContains('place.' . hash('sha256', "goslar\n"), $keys);
        $this->assertContains('place.' . hash_hmac('sha256', "goslar\n", self::SECRET), $keys);
    }

    public function testTheHitsAreNotReadableInTheCacheFile(): void
    {
        $directory = sys_get_temp_dir() . '/place-suggest-test-' . bin2hex(random_bytes(6));
        $cache = new FilesystemAdapter('', 0, $directory);

        try {
            $calls = 0;
            $http = new MockHttpClient(function () use (&$calls): MockResponse {
                ++$calls;

                return $this->fixture('photon-goslar.json');
            });
            $suggester = $this->suggester($http, self::URL, $cache);

            $first = $suggester->suggest($this->query('Goslar', 51.9061, 10.4291));
            $second = $suggester->suggest($this->query('Goslar', 51.9061, 10.4291));

            $this->assertSame(1, $calls);
            $this->assertEquals($first, $second);

            $files = array_filter(
                iterator_to_array(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)), false),
                static fn (\SplFileInfo $file): bool => $file->isFile(),
            );
            $this->assertCount(1, $files);

            foreach ($files as $file) {
                $content = (string) file_get_contents($file->getPathname());

                // Weder der Suchbegriff noch ein Treffer: Namen, Adresszeile, Koordinaten.
                foreach (['Goslar', 'goslar', 'Lindenplan', 'Hildesheimer', 'Deutschland', '51.9', '10.4', 'label', 'lat'] as $needle) {
                    $this->assertStringNotContainsString($needle, $content);
                }
            }

            // Mit einem anderen Geheimnis lässt sich der Eintrag nicht öffnen, selbst unter demselben Namen.
            $own = $cache->getItem('place.' . hash_hmac('sha256', "goslar\n51.91,10.43", self::SECRET));
            $this->assertTrue($own->isHit());
            $this->assertIsString($own->get());
            $item = $cache->getItem('place.' . hash_hmac('sha256', "goslar\n51.91,10.43", 'anders'));
            $item->set($own->get());
            $cache->save($item);
            $other = new PhotonPlaceSuggester($http, $this->logger(), $cache, self::URL, 'anders');
            $other->suggest($this->query('Goslar', 51.9061, 10.4291));
            $this->assertSame(2, $calls);
        } finally {
            $cache->clear();
            (new Filesystem())->remove($directory);
        }
    }

    public function testEveryNewEntryClearsAwayWhatHasExpired(): void
    {
        $cache = new class extends ArrayAdapter implements PruneableInterface {
            public int $pruned = 0;

            public function prune(): bool
            {
                ++$this->pruned;

                return true;
            }
        };
        $suggester = $this->suggester(new MockHttpClient(fn (): MockResponse => $this->fixture('photon-goslar.json')), self::URL, $cache);

        $seen = [];

        // Die zweite Anfrage kommt aus dem Zwischenspeicher und räumt nicht.
        foreach ([$this->query('Goslar'), $this->query('Goslar'), $this->query('Goslar', 52.5, 13.4)] as $query) {
            $suggester->suggest($query);
            $seen[] = $cache->pruned;
        }

        $this->assertSame([1, 1, 2], $seen);
    }

    public function testAnEntryFromAnotherVersionIsAskedAgain(): void
    {
        $item = $this->cache->getItem('place.' . hash_hmac('sha256', "goslar\n", self::SECRET));
        $item->set([['name' => 'Goslar']]);
        $this->cache->save($item);

        $places = $this->suggester(new MockHttpClient($this->fixture('photon-goslar.json')))->suggest($this->query('Goslar'));

        $this->assertCount(3, $places);
    }

    /**
     * @param \Closure(): MockHttpClient $http
     */
    #[DataProvider('failures')]
    public function testFailuresAreNeitherRememberedNorDescribed(\Closure $http, string $error): void
    {
        $suggester = $this->suggester($http());

        try {
            $suggester->suggest($this->query('Goslar', 51.9, 10.4));
            $this->fail('Ohne brauchbare Antwort gibt es keine Vorschläge.');
        } catch (PlaceSuggestException $exception) {
            // Kein Vorgänger: Die Ausnahme des HTTP-Clients nennt die Adresse samt Suchbegriff.
            $this->assertNull($exception->getPrevious());
            $this->assertSame('', $exception->getMessage());
        }

        $this->assertCount(1, $this->logs);
        $this->assertSame('warning', $this->logs[0]['level']);
        $this->assertSame($error, $this->logs[0]['context']['error']);
        $this->assertSame(['error', 'duration_ms'], array_keys($this->logs[0]['context']));

        $written = json_encode($this->logs, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);

        foreach (self::SECRETS as $secret) {
            $this->assertStringNotContainsString($secret, $written);
        }

        $this->assertSame([], array_filter($this->cache->getValues()), 'Ein Ausfall wird nicht gemerkt.');
    }

    /**
     * @return iterable<string, array{\Closure(): MockHttpClient, string}>
     */
    public static function failures(): iterable
    {
        $answer = static fn (string $body, int $status = 200, array $headers = []): \Closure => static fn (): MockHttpClient => new MockHttpClient(new MockResponse($body, ['http_code' => $status, 'response_headers' => $headers]));

        yield 'Dienst gestört' => [$answer('Goslar kaputt', 500), 'status-500'];
        yield 'Dienst lehnt ab' => [$answer('{"message": "q=Goslar"}', 400), 'status-400'];
        yield 'gedrosselt' => [$answer('', 429), 'status-429'];
        // Umleitungen werden nicht verfolgt: Der Suchbegriff ginge sonst an eine fremde Adresse.
        yield 'Umleitung' => [$answer('', 302, ['Location' => 'https://anderswo.example/?q=Goslar']), 'status-302'];
        yield 'kein JSON' => [$answer('<html>Goslar</html>'), 'response'];
        yield 'leer' => [$answer(''), 'response'];
        yield 'keine FeatureCollection' => [$answer('{"features": {"a": 1}}'), 'response'];
        yield 'ohne features' => [$answer('{"type": "FeatureCollection"}'), 'response'];
        yield 'zu groß' => [$answer('{"features": [], "x": "' . str_repeat('a', 250_000) . '"}'), TransportException::class];
        yield 'nicht erreichbar' => [
            static fn (): MockHttpClient => new MockHttpClient(static fn (string $method, string $url) => throw new TransportException('Could not resolve host for ' . $url)),
            TransportException::class,
        ];
        yield 'Frist überschritten' => [
            static fn (): MockHttpClient => new MockHttpClient(new MockResponse((static function (): \Generator {
                yield '{"features": [';
                // Ein leerer Abschnitt ist im MockHttpClient eine überschrittene Leerlaufzeit.
                yield '';
            })())),
            TimeoutException::class,
        ];
    }

    public function testWithoutAnAddressThereIsNoServiceAndNoRequest(): void
    {
        $calls = 0;
        $http = new MockHttpClient(function () use (&$calls): MockResponse {
            ++$calls;

            return new MockResponse('{"features": []}');
        });

        foreach (['', '   ', 'photon.komoot.io/api', 'file:///etc/passwd'] as $url) {
            $suggester = $this->suggester($http, $url);
            $this->assertFalse($suggester->isAvailable(), $url);

            try {
                $suggester->suggest($this->query('Goslar'));
                $this->fail('Ohne Dienst gibt es keine Vorschläge.');
            } catch (PlaceSuggestException) {
            }
        }

        $this->assertSame(0, $calls);
        $this->assertTrue($this->suggester($http)->isAvailable());
    }

    /**
     * @param list<mixed> $features
     *
     * @return list<PlaceSuggestion>
     */
    private function suggest(array $features): array
    {
        $body = json_encode(['type' => 'FeatureCollection', 'features' => $features], \JSON_THROW_ON_ERROR);

        return $this->suggester(new MockHttpClient(new MockResponse($body)))->suggest($this->query('Goslar'));
    }

    /**
     * @param array<string, mixed> $properties
     *
     * @return array<string, mixed>
     */
    private function feature(array $properties, mixed $longitude = 10.41, mixed $latitude = 53.25): array
    {
        return ['type' => 'Feature', 'properties' => $properties, 'geometry' => ['type' => 'Point', 'coordinates' => [$longitude, $latitude]]];
    }

    private function fixture(string $name): MockResponse
    {
        return new MockResponse((string) file_get_contents(__DIR__ . '/Fixtures/' . $name), ['response_headers' => ['Content-Type' => 'application/json']]);
    }

    private function query(string $text, ?float $latitude = null, ?float $longitude = null): PlaceQuery
    {
        $query = PlaceQuery::from($text, $latitude, $longitude);
        $this->assertNotNull($query);

        return $query;
    }

    /**
     * @param list<PlaceSuggestion> $places
     *
     * @return list<array<string, mixed>>
     */
    private function rows(array $places): array
    {
        return array_map(static fn (PlaceSuggestion $place): array => $place->toArray(), $places);
    }

    private function suggester(MockHttpClient $http, string $url = self::URL, ?CacheItemPoolInterface $cache = null): PhotonPlaceSuggester
    {
        return new PhotonPlaceSuggester($http, $this->logger(), $cache ?? $this->cache, $url, self::SECRET);
    }

    private function logger(): AbstractLogger
    {
        $record = function (string $level, string $message, array $context): void {
            $this->logs[] = ['level' => $level, 'message' => $message, 'context' => $context];
        };

        return new class($record) extends AbstractLogger {
            public function __construct(private readonly \Closure $record)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                ($this->record)((string) $level, (string) $message, $context);
            }
        };
    }
}
