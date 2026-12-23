<?php declare(strict_types=1);

namespace Tests\Criticalmass\PlannedRoute\Routing;

use App\Criticalmass\PlannedRoute\RoutePoint;
use App\Criticalmass\PlannedRoute\Routing\BRouterClient;
use App\Criticalmass\PlannedRoute\Routing\RoutedSegment;
use App\Criticalmass\PlannedRoute\Routing\RoutingProfile;
use App\Criticalmass\PlannedRoute\Routing\SegmentRequest;
use App\Criticalmass\PlannedRoute\Routing\SegmentRoutingException;
use App\Entity\PlannedRoute;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Der Client vor dem Routing-Dienst, gegen nachgestellte Antworten. Die Form der Antworten
 * folgt BRouter 1.7.11 (`FormatJson.java`, `RouteServer.java`).
 */
class BRouterClientTest extends TestCase
{
    private const string URL = 'http://127.0.0.1:17777';

    /** Was in keiner Meldung und keinem Log-Eintrag stehen darf: die Orte der Anfrage und die Adresse. */
    private const array SECRETS = ['53.25', '10.41', '53.26', '10.42', '53.2', '10.4', '127.0.0.1', '17777', 'lonlats', 'brouter'];

    /** @var list<array{level: string, message: string, context: array<mixed>}> */
    private array $logs = [];

    protected function setUp(): void
    {
        $this->logs = [];
    }

    public function testASegmentIsAskedTheWayBRouterExpectsAndReadWithElevations(): void
    {
        $requests = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = [$method, $url, $options];

            return $this->geoJson([[10.41, 53.25, 12.25], [10.415, 53.255, 14.5], [10.42, 53.26]]);
        });

        $routed = $this->client($http)->route('fastbike', [$this->segment()]);

        $this->assertCount(1, $requests);
        [$method, $url, $options] = $requests[0];

        $this->assertSame('GET', $method);
        $this->assertStringStartsWith(self::URL . '/brouter?', $url);
        parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
        // Länge vor Breite, die Punkte durch einen Strich getrennt.
        $this->assertSame([
            'lonlats' => '10.410000,53.250000|10.420000,53.260000',
            'profile' => 'fastbike',
            'alternativeidx' => '0',
            'format' => 'geojson',
        ], $query);

        // Die Frist gilt für den ganzen Aufruf, nicht nur für die Leerlaufzeit.
        $this->assertGreaterThan(0.0, $options['max_duration']);
        $this->assertLessThanOrEqual(BRouterClient::DEADLINE_SECONDS, $options['max_duration']);
        $this->assertEqualsWithDelta($options['max_duration'], $options['timeout'], 0.001);
        $this->assertSame(0, $options['max_redirects']);
        // Der Dienst spricht nur HTTP/1.1; jede Anfrage bekommt ihre eigene Verbindung.
        $this->assertSame('1.1', $options['http_version']);
        // Ungepackt: Sonst bäte der HTTP-Client um gzip, und die Größengrenze zählte gepackte Bytes.
        $this->assertSame(['Accept-Encoding: identity'], $options['normalized_headers']['accept-encoding']);

        $this->assertCount(1, $routed);
        $this->assertInstanceOf(RoutedSegment::class, $routed[0]);
        $this->assertEquals([
            new RoutePoint(53.25, 10.41, 12.3),
            new RoutePoint(53.255, 10.415, 14.5),
            // Wo der Dienst keine Höhe kennt, lässt er sie weg.
            new RoutePoint(53.26, 10.42, null),
        ], $routed[0]->points);
        $this->assertSame([], $this->logs);
    }

    public function testTheAddressMayEndWithASlash(): void
    {
        $urls = [];
        $http = new MockHttpClient(function (string $method, string $url) use (&$urls): MockResponse {
            $urls[] = $url;

            return $this->geoJson([[10.41, 53.25], [10.42, 53.26]]);
        });

        $this->client($http, ' http://routing.internal:17777/ ')->route('trekking', [$this->segment()]);

        $this->assertStringStartsWith('http://routing.internal:17777/brouter?', $urls[0]);
    }

    public function testWithoutAnAddressThereIsNoServiceAndNoRequest(): void
    {
        $http = new MockHttpClient();

        foreach (['', '   '] as $url) {
            $client = $this->client($http, $url);
            $this->assertFalse($client->isAvailable());

            try {
                $client->route('trekking', [$this->segment()]);
                $this->fail('Ohne Adresse rechnet niemand.');
            } catch (SegmentRoutingException $exception) {
                $this->assertSame(BRouterClient::MESSAGE_UNAVAILABLE, $exception->getMessage());
            }
        }

        $this->assertTrue($this->client($http)->isAvailable());
        $this->assertSame(0, $http->getRequestsCount());
    }

    public function testOnlyProfilesFromTheListReachTheService(): void
    {
        $http = new MockHttpClient();

        foreach (['car-vario', '../trekking', 'custom_1400767688382', ''] as $profile) {
            try {
                $this->client($http)->route($profile, [$this->segment()]);
                $this->fail('Dieses Profil gibt es nicht: ' . $profile);
            } catch (SegmentRoutingException) {
            }
        }

        $this->assertSame(0, $http->getRequestsCount());
    }

    public function testEveryOfferedProfileHasALabelAndFitsTheColumn(): void
    {
        $this->assertSame(RoutingProfile::Trekking, RoutingProfile::DEFAULT);
        $this->assertSame(['trekking', 'fastbike', 'fastbike-verylowtraffic', 'gravel', 'mtb'], array_column(RoutingProfile::cases(), 'value'));

        foreach (RoutingProfile::cases() as $profile) {
            $this->assertNotSame('', $profile->label());
            // planned_route.profile ist 32 Zeichen breit.
            $this->assertLessThanOrEqual(32, strlen($profile->value));
            // Der Name geht in die Adresse des Dienstes und wird dort ein Dateiname.
            $this->assertMatchesRegularExpression('/^[a-z-]+$/', $profile->value);
        }

        $this->assertCount(count(RoutingProfile::cases()), RoutingProfile::choices());
        $this->assertSame('trekking', RoutingProfile::choices()['Tourenrad']);
    }

    public function testWhereTheServiceFindsNoWayTheSegmentStaysEmpty(): void
    {
        // So antwortet BRouter: 400 und ein Satz als Text.
        $http = new MockHttpClient([
            new MockResponse("from-position not mapped in existing datafile\n", ['http_code' => 400]),
            $this->geoJson([[10.41, 53.25, 10], [10.42, 53.26, 11]]),
            new MockResponse("target island detected for section 0\n", ['http_code' => 400]),
        ]);

        $routed = $this->client($http)->route('trekking', [$this->segment(), $this->segment(), $this->segment()]);

        $this->assertNull($routed[0]);
        $this->assertInstanceOf(RoutedSegment::class, $routed[1]);
        $this->assertNull($routed[2]);
        // Kein Weg ist kein Fehler des Dienstes.
        $this->assertSame([], $this->logs);
    }

    /**
     * Sätze, mit denen BRouter sagt, dass es hier keinen Weg gibt (`RoutingEngine.java`).
     *
     * @return iterable<string, array{string}>
     */
    public static function noWayAnswers(): iterable
    {
        yield 'kein Weg am Anfang' => ['from-position not mapped in existing datafile'];
        yield 'kein Weg am Ende' => ['to-position not mapped in existing datafile'];
        yield 'Insel am Anfang' => ['start island detected for section 0'];
        yield 'Insel am Ende' => ['target island detected for section 0'];
        yield 'nichts gefunden' => ['no track found at pass=0'];
        yield 'Rechenzeit überschritten' => ['operation timeout after 10 seconds'];
        yield 'ohne Text' => [''];
    }

    #[DataProvider('noWayAnswers')]
    public function testNoWayForEverySegmentIsStillAnAnswer(string $text): void
    {
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse($text . "\n", ['http_code' => 400]));

        $this->assertSame([null, null], $this->client($http)->route('trekking', [$this->segment(), $this->segment()]));
        $this->assertSame([], $this->logs);
    }

    /**
     * Auch das meldet BRouter mit 400, es hat aber nichts mit dem Weg zu tun: abgebrochene
     * Rechnung (mehr Verbindungen als Threads), voller Speicher, kaputte oder fehlende Karten.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function operationalRefusals(): iterable
    {
        yield 'vom Dienst abgebrochen' => ['operation killed by thread-priority-watchdog after 3 seconds', 'service-killed'];
        yield 'Speicher voll' => ['memory limit reached', 'service-memory'];
        yield 'Kartendatei fehlt' => ['datafile E10_N50.rd5 not found', 'service-data'];
        yield 'Kartendatei unlesbar' => ['error reading datafile E10_N50.rd5: java.io.EOFException', 'service-data'];
        yield 'Karte passt nicht zur lookups.dat' => ['lookup version mismatch (old rd5?) lookups.dat=11 E10_N50.rd5=10', 'service-data'];
        yield 'anders geschrieben' => ['Operation killed by Thread-Priority-Watchdog after 3 seconds', 'service-killed'];
    }

    #[DataProvider('operationalRefusals')]
    public function testARefusalThatIsNotAboutTheWayCountsAsAFailedService(string $text, string $keyword): void
    {
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse($text . "\n", ['http_code' => 400]));

        $this->failure($http, [$this->segment(), $this->segment()]);

        $this->assertLoggedWithoutPlaces('error', 2, 2);
        $this->assertSame([$keyword], $this->logs[0]['context']['errors']);

        // Vom Text des Dienstes steht nichts im Log, auch nicht der Name der Datei.
        $logged = (string) json_encode($this->logs, \JSON_THROW_ON_ERROR);

        foreach (['rd5', 'E10', 'watchdog', 'seconds', 'lookups', 'datafile', 'java'] as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, $logged);
        }
    }

    public function testAnOperationalRefusalForOneSegmentDoesNotCostTheOthers(): void
    {
        $http = new MockHttpClient([
            new MockResponse("operation killed by thread-priority-watchdog after 2 seconds\n", ['http_code' => 400]),
            $this->geoJson([[10.41, 53.25, 10], [10.42, 53.26, 11]]),
            new MockResponse("target island detected for section 0\n", ['http_code' => 400]),
        ]);

        $routed = $this->client($http)->route('trekking', [$this->segment(), $this->segment(), $this->segment()]);

        $this->assertNull($routed[0]);
        $this->assertInstanceOf(RoutedSegment::class, $routed[1]);
        $this->assertNull($routed[2]);
        // Nur der abgebrochene Abschnitt ist ein Ausfall; die Insel ist eine Auskunft.
        $this->assertLoggedWithoutPlaces('warning', 1, 3);
        $this->assertSame(['service-killed'], $this->logs[0]['context']['errors']);
    }

    public function testOnlyTheBeginningOfARefusalCounts(): void
    {
        // Die Sätze des Dienstes sind kurz. Was nach den ersten 200 Bytes kommt, ist nicht
        // mehr seine Meldung und entscheidet nichts.
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse([str_repeat('x', 120), str_repeat('x', 130), ' memory limit reached'], ['http_code' => 400]));

        $this->assertSame([null], $this->client($http)->route('trekking', [$this->segment()]));
        $this->assertSame([], $this->logs);
    }

    public function testARefusalMayArriveInPieces(): void
    {
        // Über zwei Stücke verteilt, aber noch am Anfang: Das zählt.
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse(['operation killed by thread-', 'priority-watchdog after 3 seconds'], ['http_code' => 400]));

        $this->failure($http, [$this->segment()]);
        $this->assertLoggedWithoutPlaces('error', 1, 1);
        $this->assertSame(['service-killed'], $this->logs[0]['context']['errors']);
    }

    public function testATimeoutSaysNothingAboutPlaces(): void
    {
        // Ein leerer Abschnitt im Körper ist bei MockResponse die Leerlauf-Frist. Die
        // Ausnahme des HTTP-Clients nennt dabei die ganze Adresse mit den Koordinaten.
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse((static function (): \Generator {
            yield '';
        })()));

        $exception = $this->failure($http, [$this->segment()]);

        $this->assertSame(BRouterClient::MESSAGE_FAILED, $exception->getMessage());
        $this->assertSame(1, $http->getRequestsCount());
        $this->assertLoggedWithoutPlaces('error', 1, 1);
    }

    public function testAConnectionErrorSaysNothingAboutPlaces(): void
    {
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['error' => 'Failed to connect to 127.0.0.1 port 17777 for /brouter?lonlats=10.41,53.25|10.42,53.26']));

        $this->failure($http, [$this->segment(), $this->segment()]);

        $this->assertLoggedWithoutPlaces('error', 2, 2);
    }

    public function testAnExceptionFromTheHttpClientItselfIsCaughtToo(): void
    {
        $http = new MockHttpClient(static function (string $method, string $url): never {
            throw new \RuntimeException('Kaputt bei ' . $url);
        });

        $this->failure($http, [$this->segment()]);

        $this->assertLoggedWithoutPlaces('error', 1, 1);
    }

    /**
     * @return iterable<string, array{MockResponse}>
     */
    public static function unusableAnswers(): iterable
    {
        yield 'kein JSON' => [new MockResponse('kaputt')];
        yield 'abgeschnittenes JSON' => [new MockResponse('{"type": "FeatureCollection", "features": [{"geometry": {"type": "LineString", "coordinates": [[10.41, 53.25')];
        yield 'leer' => [new MockResponse('')];
        yield 'JSON ohne Verlauf' => [new MockResponse('{"type": "FeatureCollection", "features": []}')];
        yield 'Zahl statt Objekt' => [new MockResponse('7')];
        yield 'Punkt statt Linie' => [new MockResponse((string) json_encode(['features' => [['geometry' => ['type' => 'Point', 'coordinates' => [10.41, 53.25]]]]]))];
        yield 'nur ein Punkt' => [self::lineString([[10.41, 53.25, 12]])];
        yield 'Koordinate als Text' => [self::lineString([['10.41', '53.25'], [10.42, 53.26]])];
        yield 'Punkt auf 0/0' => [self::lineString([[10.41, 53.25], [0, 0], [10.42, 53.26]])];
        yield 'Punkt außerhalb der Erde' => [self::lineString([[10.41, 53.25], [10.42, 95.0]])];
        yield 'Verlauf als Objekt' => [new MockResponse((string) json_encode(['features' => [['geometry' => ['type' => 'LineString', 'coordinates' => ['a' => [10.41, 53.25], 'b' => [10.42, 53.26]]]]]]))];
        yield 'mehr Punkte als eine Route fasst' => [self::lineString(array_fill(0, PlannedRoute::MAX_POINTS + 1, [10.41, 53.25]))];
        yield 'innerer Fehler des Dienstes' => [new MockResponse('', ['http_code' => 500])];
        yield 'Umleitung' => [new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => 'http://example.org/']])];
        yield 'unbekannter Pfad' => [new MockResponse('', ['http_code' => 404])];
    }

    #[DataProvider('unusableAnswers')]
    public function testAnUnusableAnswerCountsAsAFailedService(MockResponse $response): void
    {
        $this->failure(new MockHttpClient([$response]), [$this->segment()]);

        $this->assertLoggedWithoutPlaces('error', 1, 1);
    }

    public function testOneFailedSegmentDoesNotCostTheOthers(): void
    {
        $http = new MockHttpClient([
            $this->geoJson([[10.41, 53.25, 10], [10.42, 53.26, 11]]),
            new MockResponse('kaputt'),
            new MockResponse('', ['http_code' => 400]),
            new MockResponse('', ['error' => 'Verbindung weg zu ' . self::URL]),
        ]);

        $routed = $this->client($http)->route('trekking', [$this->segment(), $this->segment(), $this->segment(), $this->segment()]);

        $this->assertInstanceOf(RoutedSegment::class, $routed[0]);
        $this->assertSame([null, null, null], array_slice($routed, 1));
        $this->assertLoggedWithoutPlaces('warning', 2, 4);
    }

    /**
     * @return iterable<string, array{SegmentRequest}>
     */
    public static function segmentsThatNeverLeave(): iterable
    {
        $place = new RoutePoint(53.25, 10.41);

        yield 'Start auf 0/0' => [new SegmentRequest(new RoutePoint(0.0, 0.0), $place)];
        yield 'Ziel auf 0/0' => [new SegmentRequest($place, new RoutePoint(0.0, 0.0))];
        // 0,46 Grad Breite sind gut 51 km.
        yield 'weiter als die Grenze' => [new SegmentRequest(new RoutePoint(53.0, 10.0), new RoutePoint(53.46, 10.0))];
        yield 'quer durch Europa' => [new SegmentRequest($place, new RoutePoint(48.78, 9.18))];
        yield 'Breite außerhalb der Erde' => [new SegmentRequest(new RoutePoint(90.5, 10.41), new RoutePoint(90.4, 10.41))];
        yield 'Länge außerhalb der Erde' => [new SegmentRequest(new RoutePoint(53.25, 180.5), new RoutePoint(53.25, 180.4))];
        yield 'keine Zahl' => [new SegmentRequest(new RoutePoint(\NAN, 10.41), $place)];
        yield 'Anfang und Ende am selben Ort' => [new SegmentRequest($place, $place)];
    }

    #[DataProvider('segmentsThatNeverLeave')]
    public function testSegmentsTheEndpointWouldRefuseNeverReachTheService(SegmentRequest $segment): void
    {
        $http = new MockHttpClient($this->geoJson([[10.41, 53.25], [10.42, 53.26]]));

        $this->assertFalse($segment->isRoutable());
        // Allein: kein Weg, keine Anfrage, kein Fehler.
        $this->assertSame([null], $this->client($http)->route('trekking', [$segment]));
        $this->assertSame(0, $http->getRequestsCount());

        // Neben einem brauchbaren Abschnitt: Nur der geht hinaus.
        $routed = $this->client($http)->route('trekking', [$segment, $this->segment()]);
        $this->assertNull($routed[0]);
        $this->assertInstanceOf(RoutedSegment::class, $routed[1]);
        $this->assertSame(1, $http->getRequestsCount());
        $this->assertSame([], $this->logs);
    }

    public function testJustBelowTheDistanceLimitIsRouted(): void
    {
        $http = new MockHttpClient($this->geoJson([[10.0, 53.0], [10.0, 53.44]]));

        // 0,44 Grad Breite sind knapp 49 km.
        $routed = $this->client($http)->route('trekking', [new SegmentRequest(new RoutePoint(53.0, 10.0), new RoutePoint(53.44, 10.0))]);

        $this->assertInstanceOf(RoutedSegment::class, $routed[0]);
    }

    public function testSegmentsOfACallRunTogetherButNeverMoreThanTheServiceHasThreads(): void
    {
        $events = [];
        $number = 0;
        $http = new MockHttpClient(function () use (&$events, &$number): MockResponse {
            $index = $number++;
            $events[] = 'gefragt ' . $index;
            $body = (string) json_encode(['features' => [['geometry' => ['type' => 'LineString', 'coordinates' => [[10.41, 53.25, $index], [10.42, 53.26, $index]]]]]]);

            // Der Körper wird erst erzeugt, wenn die Antwort gelesen wird.
            return new MockResponse((static function () use (&$events, $index, $body): \Generator {
                $events[] = 'gelesen ' . $index;

                yield $body;
            })());
        });

        $routed = $this->client($http)->route('trekking', array_fill(0, 6, $this->segment()));

        $asked = static fn (int ...$numbers): array => array_map(static fn (int $n): string => 'gefragt ' . $n, $numbers);

        // Erst sind vier Anfragen unterwegs, dann wird gelesen; die übrigen zwei folgen als zweiter Schub.
        $this->assertSame(BRouterClient::PARALLEL, 4);
        $this->assertSame($asked(0, 1, 2, 3), array_slice($events, 0, 4));
        $this->assertSame('gelesen 0', $events[4]);
        $this->assertSame($asked(4, 5), array_values(array_filter(array_slice($events, 5), static fn (string $event): bool => str_starts_with($event, 'gefragt'))));
        $this->assertSame(array_search('gefragt 4', $events, true), array_search('gelesen 3', $events, true) + 1);

        // Die Ergebnisse stehen in der Reihenfolge der Abschnitte.
        $this->assertCount(6, $routed);

        foreach ($routed as $index => $segment) {
            $this->assertInstanceOf(RoutedSegment::class, $segment);
            $this->assertSame((float) $index, $segment->points[0]->elevation);
        }
    }

    public function testOnceTheDeadlineHasPassedNothingMoreIsAsked(): void
    {
        $http = new MockHttpClient($this->geoJson([[10.41, 53.25], [10.42, 53.26]]));

        $this->failure($http, [$this->segment(), $this->segment()], 0.0);

        $this->assertSame(0, $http->getRequestsCount());
        $this->assertLoggedWithoutPlaces('error', 2, 2);
        $this->assertSame(['deadline'], $this->logs[0]['context']['errors']);
    }

    public function testEveryRequestOnlyGetsWhatIsLeftOfTheDeadline(): void
    {
        $durations = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$durations): MockResponse {
            $durations[] = $options['max_duration'];

            return $this->geoJson([[10.41, 53.25], [10.42, 53.26]]);
        });

        // Ein Abschnitt je Schub: Zwischen den Schüben vergeht Zeit.
        (new BRouterClient($http, $this->logger(), self::URL, 5.0, 1))->route('trekking', [$this->segment(), $this->segment(), $this->segment()]);

        $this->assertCount(3, $durations);
        $this->assertLessThanOrEqual(5.0, $durations[0]);
        $this->assertLessThan($durations[0], $durations[1]);
        $this->assertLessThan($durations[1], $durations[2]);
        $this->assertGreaterThan(0.0, $durations[2]);
    }

    public function testElevationsOutsideTheEarthAreDropped(): void
    {
        $http = new MockHttpClient($this->geoJson([[10.41, 53.25, 12000], [10.415, 53.255, -700.5], [10.42, 53.26, 'hoch'], [10.43, 53.27, 300]]));

        $routed = $this->client($http)->route('trekking', [$this->segment()]);

        $this->assertInstanceOf(RoutedSegment::class, $routed[0]);
        $this->assertSame([null, null, null, 300.0], array_map(static fn (RoutePoint $point): ?float => $point->elevation, $routed[0]->points));
    }

    public function testAnAnswerThatIsTooLargeIsNotRead(): void
    {
        $http = new MockHttpClient([new MockResponse(str_repeat(' ', 4_000_001) . '{"features": []}')]);

        $this->failure($http, [$this->segment()]);

        $this->assertLoggedWithoutPlaces('error', 1, 1);
    }

    /**
     * Ruft den Dienst und erwartet, dass er als Ganzes ausfällt. Die Ausnahme trägt weder
     * Adresse noch Koordinaten und auch keine Ursache, die sie trüge.
     *
     * @param list<SegmentRequest> $segments
     */
    private function failure(MockHttpClient $http, array $segments, float $deadline = BRouterClient::DEADLINE_SECONDS): SegmentRoutingException
    {
        try {
            (new BRouterClient($http, $this->logger(), self::URL, $deadline))->route('trekking', $segments);
        } catch (SegmentRoutingException $exception) {
            $this->assertSame(BRouterClient::MESSAGE_FAILED, $exception->getMessage());
            $this->assertNull($exception->getPrevious(), 'Die Ursache nennt die Adresse und darf nicht mitreisen.');
            $this->assertWithoutPlaces($exception->getMessage());

            return $exception;
        }

        $this->fail('Der Dienst hätte als ausgefallen gelten müssen.');
    }

    /**
     * Genau ein Eintrag, und darin nur Fehlerklassen, Zahlen und die Dauer.
     */
    private function assertLoggedWithoutPlaces(string $level, int $failed, int $segments): void
    {
        $this->assertCount(1, $this->logs);
        $log = $this->logs[0];

        $this->assertSame($level, $log['level']);
        $this->assertSame(['errors', 'failed', 'segments', 'duration_ms'], array_keys($log['context']));
        $this->assertSame($failed, $log['context']['failed']);
        $this->assertSame($segments, $log['context']['segments']);
        $this->assertIsInt($log['context']['duration_ms']);
        $this->assertGreaterThanOrEqual(0, $log['context']['duration_ms']);
        $this->assertNotSame([], $log['context']['errors']);

        foreach ($log['context']['errors'] as $error) {
            $this->assertIsString($error);
            // Ein Klassenname oder ein kurzes Kennwort, nie eine Meldung.
            $this->assertMatchesRegularExpression('/^[A-Za-z\\\\_]+(-(\d{3}|[a-z]+))?$/', $error);
        }

        $this->assertWithoutPlaces($log['message'] . ' ' . json_encode($log['context'], \JSON_THROW_ON_ERROR));
    }

    private function assertWithoutPlaces(string $text): void
    {
        foreach (self::SECRETS as $secret) {
            $this->assertStringNotContainsStringIgnoringCase($secret, $text);
        }
    }

    private function client(MockHttpClient $http, string $url = self::URL): BRouterClient
    {
        return new BRouterClient($http, $this->logger(), $url);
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

    /**
     * Rund 1,3 km in Lüneburg.
     */
    private function segment(): SegmentRequest
    {
        return new SegmentRequest(new RoutePoint(53.25, 10.41), new RoutePoint(53.26, 10.42));
    }

    /**
     * Die Antwort von BRouter mit `format=geojson`, gekürzt um das, was hier niemand liest.
     *
     * @param list<array<mixed>> $coordinates [Länge, Breite, Höhe]
     */
    private function geoJson(array $coordinates): MockResponse
    {
        return self::lineString($coordinates);
    }

    /**
     * @param list<array<mixed>> $coordinates
     */
    private static function lineString(array $coordinates): MockResponse
    {
        return new MockResponse((string) json_encode([
            'type' => 'FeatureCollection',
            'features' => [[
                'type' => 'Feature',
                'properties' => [
                    'creator' => 'BRouter-1.7.11',
                    'name' => 'brouter_trekking_0',
                    'track-length' => '1312',
                    'filtered ascend' => '4',
                    'plain-ascend' => '2',
                    'total-time' => '251',
                    'messages' => [['Longitude', 'Latitude', 'Elevation', 'Distance'], ['10410000', '53250000', '12', '100']],
                ],
                'geometry' => ['type' => 'LineString', 'coordinates' => $coordinates],
            ]],
        ]), ['response_headers' => ['Content-Type' => 'application/vnd.geo+json; charset=utf-8']]);
    }
}
