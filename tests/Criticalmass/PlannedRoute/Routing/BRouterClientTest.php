<?php declare(strict_types=1);

namespace Tests\Criticalmass\PlannedRoute\Routing;

use App\Criticalmass\PlannedRoute\RoutePoint;
use App\Criticalmass\PlannedRoute\Routing\BRouterClient;
use App\Criticalmass\PlannedRoute\Routing\RoutedSegment;
use App\Criticalmass\PlannedRoute\Routing\RoutingPreference;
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

        // Der Ausfall ist als solcher zu erkennen, damit der Editor noch einmal fragen kann.
        $this->assertTrue($routed[0]?->failed);
        $this->assertSame([], $routed[0]->points);
        $this->assertFalse($routed[1]?->failed);
        $this->assertNotSame([], $routed[1]->points);
        $this->assertNull($routed[2]);
        // Nur der abgebrochene Abschnitt ist ein Ausfall; die Insel ist eine Auskunft.
        $this->assertLoggedWithoutPlaces('warning', 1, 3);
        $this->assertSame(['service-killed'], $this->logs[0]['context']['errors']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function runningTimeLimits(): iterable
    {
        yield 'wie der Dienst es schreibt' => ['operation timeout after 10 seconds'];
        yield 'anders geschrieben' => ['Operation Timeout After 10 Seconds'];
    }

    #[DataProvider('runningTimeLimits')]
    public function testARunningTimeLimitIsAnOutageButTheServiceCountsAsReachable(string $text): void
    {
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse($text . "\n", ['http_code' => 400]));

        // Keine Ausnahme: Der Dienst hat geantwortet, nur nicht mit einem Weg.
        $routed = $this->client($http)->route('trekking', [$this->segment(), $this->segment()]);

        $this->assertCount(2, $routed);

        foreach ($routed as $segment) {
            $this->assertInstanceOf(RoutedSegment::class, $segment);
            $this->assertTrue($segment->failed);
            $this->assertTrue($segment->timedOut);
            $this->assertSame([], $segment->points);
        }

        $this->assertSame(2, $http->getRequestsCount());
        // Auf `error`, damit es dort ankommt, wo Warnungen verworfen werden.
        $this->assertLoggedWithoutPlaces('error', 2, 2);
        $this->assertSame(['service-timeout'], $this->logs[0]['context']['errors']);
        $this->assertSame('Routing-Dienst: Abschnitte nicht gerechnet.', $this->logs[0]['message']);

        $logged = (string) json_encode($this->logs, \JSON_THROW_ON_ERROR);

        foreach (['seconds', 'operation'] as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, $logged);
        }
    }

    public function testARunningTimeLimitForOneSegmentDoesNotCostTheOthers(): void
    {
        $http = new MockHttpClient([
            new MockResponse("operation timeout after 10 seconds\n", ['http_code' => 400]),
            $this->geoJson([[10.41, 53.25, 10], [10.42, 53.26, 11]]),
            new MockResponse("target island detected for section 0\n", ['http_code' => 400]),
        ]);

        $routed = $this->client($http)->route('trekking', [$this->segment(), $this->segment(), $this->segment()]);

        $this->assertTrue($routed[0]?->timedOut);
        $this->assertTrue($routed[0]->failed);
        $this->assertFalse($routed[1]?->failed);
        $this->assertFalse($routed[1]->timedOut);
        $this->assertNotSame([], $routed[1]->points);
        $this->assertNull($routed[2]);
        $this->assertLoggedWithoutPlaces('error', 1, 3);
        $this->assertSame(['service-timeout'], $this->logs[0]['context']['errors']);
    }

    public function testARunningTimeLimitIsToldApartFromOtherOutages(): void
    {
        $http = new MockHttpClient([
            new MockResponse("operation killed by thread-priority-watchdog after 2 seconds\n", ['http_code' => 400]),
            new MockResponse("operation timeout after 10 seconds\n", ['http_code' => 400]),
            $this->geoJson([[10.41, 53.25, 10], [10.42, 53.26, 11]]),
        ]);

        $routed = $this->client($http)->route('trekking', [$this->segment(), $this->segment(), $this->segment()]);

        $this->assertTrue($routed[0]?->failed);
        $this->assertFalse($routed[0]->timedOut);
        $this->assertTrue($routed[1]?->timedOut);
        $this->assertFalse($routed[2]?->failed);
        // Ein Eintrag für beide, auf der höheren Stufe.
        $this->assertLoggedWithoutPlaces('error', 2, 3);
        $this->assertSame(['service-killed', 'service-timeout'], $this->logs[0]['context']['errors']);
    }

    public function testARunningTimeLimitForAnAlternativeIsOnlyAMissingAlternative(): void
    {
        $http = new MockHttpClient(static function (string $method, string $url): MockResponse {
            parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
            $alternative = (int) $query['alternativeidx'];

            return 2 === $alternative
                ? new MockResponse("operation timeout after 10 seconds\n", ['http_code' => 400])
                : self::climb($alternative, [10, 20, 10]);
        });

        $routed = $this->client($http)->route('trekking', [$this->segment()], RoutingPreference::Hilly);

        $this->assertInstanceOf(RoutedSegment::class, $routed[0]);
        $this->assertFalse($routed[0]->failed);
        $this->assertFalse($routed[0]->timedOut);
        $this->assertNotSame([], $routed[0]->points);
        $this->assertLoggedWithoutPlaces('warning', 1, 1);
        $this->assertSame(['service-timeout'], $this->logs[0]['context']['errors']);
        $this->assertStringContainsString('Alternativen', $this->logs[0]['message']);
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
        // Kaputte Antwort und Verbindungsfehler sind Ausfälle, die leere Absage heißt „kein Weg“.
        $this->assertTrue($routed[1]?->failed);
        $this->assertNull($routed[2]);
        $this->assertTrue($routed[3]?->failed);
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
        $http = new MockHttpClient($this->geoJson([[10.41, 53.25, 12000], [10.413, 53.253, -700.5], [10.417, 53.257, 'hoch'], [10.42, 53.26, 300]]));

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

    public function testParametersOfAPreferenceTravelWithALiteralColon(): void
    {
        $urls = [];
        $http = $this->recording($urls);

        $this->client($http)->route('trekking', [$this->segment()], RoutingPreference::Flat);

        $this->assertCount(1, $urls);
        // BRouter dekodiert den Schlüssel nicht: `profile%3Auphillcost` überliest er still.
        $this->assertStringContainsString('&profile:uphillcost=200&', $urls[0]);
        $this->assertStringContainsString('&profile:downhillcutoff=0.5', $urls[0]);
        $this->assertStringNotContainsStringIgnoringCase('%3A', $urls[0]);
        $this->assertSame([], $this->logs);
    }

    public function testTheBalancedRequestIsWhatItAlwaysWas(): void
    {
        $urls = [];
        $http = $this->recording($urls);

        $this->client($http)->route('gravel', [$this->segment()]);
        $this->client($http)->route('gravel', [$this->segment()], RoutingPreference::Balanced);

        $this->assertSame(self::URL . '/brouter?' . self::QUERY_HEAD . '&profile=gravel&alternativeidx=0&format=geojson', $urls[0]);
        $this->assertSame($urls[0], $urls[1]);
    }

    /**
     * Was hinter `lonlats` in der Adresse steht, je Streckenführung und Radprofil.
     *
     * @return iterable<string, array{RoutingPreference, string, string}>
     */
    public static function queries(): iterable
    {
        $costs = '&profile:uphillcost=200&profile:downhillcost=200&profile:uphillcutoff=0.5&profile:downhillcutoff=0.5';

        $table = [
            'balanced' => ['trekking' => '', 'fastbike' => '', 'fastbike-verylowtraffic' => '', 'gravel' => '', 'mtb' => ''],
            'shortest' => ['trekking' => '', 'fastbike' => '', 'fastbike-verylowtraffic' => '', 'gravel' => '', 'mtb' => ''],
            'comfortable' => [
                'trekking' => '&profile:avoid_unsafe=1&profile:consider_traffic=1&profile:consider_noise=1',
                'fastbike' => '&profile:consider_traffic=1&profile:consider_noise=1',
                'fastbike-verylowtraffic' => '&profile:consider_noise=1',
                'gravel' => '&profile:prefer_cycle_routes=1&profile:consider_traffic_estimate=1&profile:avoid_noise=1',
                'mtb' => '&profile:avoid_unsafe=1&profile:cycleroutes_pref=1',
            ],
            'flat' => [
                'trekking' => $costs,
                'fastbike' => $costs,
                'fastbike-verylowtraffic' => $costs,
                'gravel' => '&profile:consider_elevation=1',
                'mtb' => '&profile:uphillcost=200&profile:downhillcost=200',
            ],
        ];

        foreach ($table as $preference => $profiles) {
            foreach ($profiles as $profile => $parameters) {
                yield $preference . ' / ' . $profile => [
                    RoutingPreference::from($preference),
                    $profile,
                    '&profile=' . ('shortest' === $preference ? 'shortest' : $profile) . '&alternativeidx=0&format=geojson' . $parameters,
                ];
            }
        }
    }

    #[DataProvider('queries')]
    public function testEveryPreferenceAsksExactlyWhatTheTableSays(RoutingPreference $preference, string $profile, string $tail): void
    {
        $urls = [];
        $http = $this->recording($urls);

        $this->client($http)->route($profile, [$this->segment()], $preference);

        $this->assertSame([self::URL . '/brouter?' . self::QUERY_HEAD . $tail], $urls);
        // `shortest` ist kein Radprofil und steht nur bei der kürzesten Strecke in der Adresse.
        $this->assertSame(RoutingPreference::Shortest === $preference, str_contains($urls[0], 'shortest'));
    }

    public function testAnUnknownProfileNeverLeavesWhateverThePreference(): void
    {
        $http = new MockHttpClient();

        foreach (RoutingPreference::cases() as $preference) {
            foreach (['shortest', 'car-vario', ''] as $profile) {
                try {
                    $this->client($http)->route($profile, [$this->segment()], $preference);
                    $this->fail('Dieses Profil gibt es nicht: ' . $profile);
                } catch (SegmentRoutingException) {
                }
            }
        }

        $this->assertSame(0, $http->getRequestsCount());
    }

    public function testManyMetersOfClimbAskTheBaseFirstAndThenThreeAlternativesNeverMoreAtOnce(): void
    {
        $events = [];
        $http = new MockHttpClient(function (string $method, string $url) use (&$events): MockResponse {
            parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
            $name = $query['lonlats'] . ' #' . $query['alternativeidx'];
            $events[] = 'gefragt ' . $name;
            $this->assertSame('trekking', $query['profile']);
            $this->assertSame(['lonlats', 'profile', 'alternativeidx', 'format'], array_keys($query));
            [$from, $to] = array_map(static fn (string $place): array => array_map(floatval(...), explode(',', $place)), explode('|', $query['lonlats']));
            $body = (string) json_encode(['features' => [['geometry' => ['type' => 'LineString', 'coordinates' => [[...$from, 10], [...$to, 10]]]]]]);

            return new MockResponse((static function () use (&$events, $name, $body): \Generator {
                $events[] = 'gelesen ' . $name;

                yield $body;
            })());
        });

        $second = new SegmentRequest(new RoutePoint(53.26, 10.42), new RoutePoint(53.27, 10.43));
        $routed = $this->client($http)->route('trekking', [$this->segment(), $second], RoutingPreference::Hilly);

        $a = '10.410000,53.250000|10.420000,53.260000';
        $b = '10.420000,53.260000|10.430000,53.270000';
        $asked = array_values(array_filter($events, static fn (string $event): bool => str_starts_with($event, 'gefragt')));

        // Erst die Basis jedes Abschnitts, dann die Alternativen in Schüben zu höchstens vier.
        $this->assertSame([
            "gefragt $a #0", "gefragt $b #0",
            "gefragt $a #1", "gefragt $a #2", "gefragt $a #3", "gefragt $b #1",
            "gefragt $b #2", "gefragt $b #3",
        ], $asked);
        $this->assertSame(array_slice($asked, 0, 2), array_slice($events, 0, 2));
        $this->assertSame(["gelesen $a #0", "gelesen $b #0"], array_slice($events, 2, 2));
        // Keine Alternative geht hinaus, bevor die Basis gelesen ist, und der nächste Schub erst nach dem Lesen.
        $this->assertSame(array_slice($asked, 2, 4), array_slice($events, 4, 4));
        $this->assertSame(array_search("gefragt $b #2", $events, true), array_search("gelesen $b #1", $events, true) + 1);

        $this->assertCount(2, $routed);
        $this->assertInstanceOf(RoutedSegment::class, $routed[0]);
        $this->assertInstanceOf(RoutedSegment::class, $routed[1]);
        $this->assertSame([], $this->logs);
    }

    public function testAnAlternativeThatWouldNotFinishInTimeIsNotAsked(): void
    {
        $asked = [];
        // Die Basis braucht eine halbe Sekunde von zweieinhalb: Alternative 1 (geschätzt das
        // Dreifache der Basis) passt in den Rest, Alternative 2 und 3 nicht mehr.
        $http = new MockHttpClient(static function (string $method, string $url) use (&$asked): MockResponse {
            parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
            $alternative = (int) $query['alternativeidx'];
            $asked[] = $alternative;

            if (0 === $alternative) {
                usleep(500_000);
            }

            return self::climb($alternative, [10, 20 + 10 * $alternative, 10]);
        });

        $started = microtime(true);
        $routed = (new BRouterClient($http, $this->logger(), self::URL, 2.5))->route('trekking', [$this->segment()], RoutingPreference::Hilly);

        $this->assertSame([0, 1], $asked);
        $this->assertLessThan(2.0, microtime(true) - $started);
        $this->assertInstanceOf(RoutedSegment::class, $routed[0]);
        $this->assertSame(self::alternativeLongitude(1, false), $routed[0]->points[1]->longitude);
        // Was nicht gefragt wurde, steht als Warnung da, ohne Orte.
        $this->assertLoggedWithoutPlaces('warning', 2, 1);
        $this->assertSame('Routing-Dienst: Alternativen nicht gerechnet.', $this->logs[0]['message']);
        $this->assertSame(['deadline'], $this->logs[0]['context']['errors']);
    }

    public function testAWayThatDoesNotArriveAtThePlaceIsNoWay(): void
    {
        // Der Dienst zieht den Zielpunkt über einen Kilometer weit aufs Wegenetz und antwortet mit 200.
        $far = $this->geoJson([[10.41, 53.25, 10], [10.415, 53.255, 11], [10.43, 53.27, 12]]);
        $this->assertSame([null], $this->client(new MockHttpClient($far))->route('trekking', [$this->segment()]));

        $farStart = $this->geoJson([[10.40, 53.24, 10], [10.415, 53.255, 11], [10.42, 53.26, 12]]);
        $this->assertSame([null], $this->client(new MockHttpClient($farStart))->route('trekking', [$this->segment()]));

        // Ein paar hundert Meter sind das gewöhnliche Einrasten.
        $near = $this->geoJson([[10.412, 53.251, 10], [10.415, 53.255, 11], [10.418, 53.259, 12]]);
        $routed = $this->client(new MockHttpClient($near))->route('trekking', [$this->segment()]);
        $this->assertInstanceOf(RoutedSegment::class, $routed[0]);
        $this->assertSame([], $this->logs);
    }

    public function testAWayThatDoesNotArriveGetsNeitherAlternativesNorASecondAttempt(): void
    {
        $far = static fn (): MockResponse => self::lineString([[10.41, 53.25, 10], [10.43, 53.27, 12]]);

        $http = new MockHttpClient($far);
        $this->assertSame([null], $this->client($http)->route('trekking', [$this->segment()], RoutingPreference::Hilly));
        $this->assertSame(1, $http->getRequestsCount());

        $http = new MockHttpClient($far);
        $this->assertSame([null], $this->client($http)->route('mtb', [$this->segment()]));
        $this->assertSame(1, $http->getRequestsCount());
        $this->assertSame([], $this->logs);
    }

    /**
     * Kandidaten je `alternativeidx` und die Alternative, die gewinnen soll. Ein Kandidat ist
     * eine Liste von Höhen (der Weg führt gerade zum Ziel) oder `[Höhen, true]` für einen Weg
     * mit großem Umweg.
     *
     * @return iterable<string, array{array<int, mixed>, int}>
     */
    public static function climbs(): iterable
    {
        yield 'der größte Anstieg gewinnt' => [[[10, 20, 10], [10, 40, 10], [10, 90, 10], [10, 60, 10]], 2];
        yield 'die Basis bleibt, wenn keine mehr Anstieg hat' => [[[10, 60, 10], [10, 40, 10], [10, 60, 10], [10, 20, 10]], 0];
        yield 'bei Gleichstand der kleinere Index' => [[[10, 20, 10], [10, 70, 10], [10, 70, 10], [10, 70, 10]], 1];
        yield 'zu lang scheidet aus' => [[[10, 20, 10], [10, 40, 10], [[10, 500, 10], true], [10, 30, 10]], 1];
        yield 'nur zu lange Kandidaten: die Basis' => [[[10, 20, 10], [[10, 400, 10], true], [[10, 500, 10], true], [[10, 300, 10], true]], 0];
        yield 'ohne Höhen zählt der Anstieg als null' => [[[null, null, null], [null, null, null], [10, 50, 10], [null, null, null]], 2];
        yield 'gar keine Höhen: die Basis' => [[[null, null, null], [null, null, null], [null, null, null], [null, null, null]], 0];
        yield 'eine Alternative ohne Weg fehlt nur' => [[[10, 20, 10], 400, [10, 50, 10], 400], 2];
        yield 'eine Alternative mit innerem Fehler fehlt nur' => [[[10, 20, 10], [10, 80, 10], 500, [10, 50, 10]], 1];
    }

    /**
     * @param array<int, mixed> $candidates
     */
    #[DataProvider('climbs')]
    public function testManyMetersOfClimbTakeTheCandidateWithTheMostAscent(array $candidates, int $winner): void
    {
        $routed = $this->client($this->alternatives($candidates))->route('trekking', [$this->segment()], RoutingPreference::Hilly);

        $this->assertCount(1, $routed);
        $this->assertInstanceOf(RoutedSegment::class, $routed[0]);
        // Die Länge des mittleren Punkts verrät, welche Alternative es ist.
        $this->assertSame(self::alternativeLongitude($winner, is_array($candidates[$winner]) && true === ($candidates[$winner][1] ?? null)), $routed[0]->points[1]->longitude);

        if (in_array(500, $candidates, true)) {
            // Eine ausgefallene Alternative ist kein Ausfall des Abschnitts, nur eine Warnung.
            $this->assertLoggedWithoutPlaces('warning', 1, 1);
            $this->assertSame(['status-500'], $this->logs[0]['context']['errors']);
            $this->assertStringContainsString('Alternativen', $this->logs[0]['message']);
        } else {
            $this->assertSame([], $this->logs);
        }
    }

    public function testTheDetourLimitIsOneAndAHalfTimesTheBase(): void
    {
        $this->assertSame(1.5, BRouterClient::MAX_DETOUR_FACTOR);
    }

    public function testManyMetersOfClimbWithoutAWayForTheBaseIsNoWay(): void
    {
        // Die Basis meldet „kein Weg“; was die Alternativen sagen, zählt dann nicht.
        $http = $this->alternatives([400, [10, 90, 10], [10, 50, 10], 500]);

        $this->assertSame([null], $this->client($http)->route('trekking', [$this->segment()], RoutingPreference::Hilly));
        // Ohne Weg für die Basis wird keine Alternative gefragt.
        $this->assertSame(1, $http->getRequestsCount());
        $this->assertSame([], $this->logs);
    }

    public function testManyMetersOfClimbWithoutABaseCountAsAFailedService(): void
    {
        // Ohne Basis hat der Längendeckel keinen Bezug: Die Kandidaten werden nicht verwendet.
        $http = $this->alternatives([500, [10, 90, 10], [10, 50, 10], 500]);

        try {
            $this->client($http)->route('trekking', [$this->segment()], RoutingPreference::Hilly);
            $this->fail('Ohne Basis gilt der Abschnitt als ausgefallen.');
        } catch (SegmentRoutingException $exception) {
            $this->assertSame(BRouterClient::MESSAGE_FAILED, $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }

        // Gezählt wird der Abschnitt, nicht jede seiner Anfragen.
        $this->assertLoggedWithoutPlaces('error', 1, 1);
        $this->assertSame(['status-500'], $this->logs[0]['context']['errors']);
    }

    public function testAFailedBaseOfOneSegmentDoesNotCostTheOthers(): void
    {
        $number = 0;
        $http = new MockHttpClient(function (string $method, string $url) use (&$number): MockResponse {
            parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
            $alternative = (int) $query['alternativeidx'];

            // Erster Abschnitt: Die Basis fällt aus, Alternativen bekommt er dann keine.
            // Zweiter: alles da, Alternative 3 steigt am meisten.
            if (0 === $number++) {
                return new MockResponse('', ['http_code' => 500]);
            }

            return self::climb($alternative, [10, 20 + 10 * $alternative, 10]);
        });

        $routed = $this->client($http)->route('trekking', [$this->segment(), $this->segment()], RoutingPreference::Hilly);

        $this->assertTrue($routed[0]?->failed);
        $this->assertInstanceOf(RoutedSegment::class, $routed[1]);
        $this->assertFalse($routed[1]->failed);
        $this->assertSame(self::alternativeLongitude(3, false), $routed[1]->points[1]->longitude);
        $this->assertSame(5, $number);
        $this->assertLoggedWithoutPlaces('warning', 1, 2);
        $this->assertSame('Routing-Dienst: Abschnitte nicht gerechnet.', $this->logs[0]['message']);
    }

    public function testFailedAlternativesSayNothingAboutPlaces(): void
    {
        $http = new MockHttpClient(static function (string $method, string $url): MockResponse {
            parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
            $alternative = (int) $query['alternativeidx'];

            return match ($alternative) {
                0 => self::climb(0, [10, 20, 10]),
                1 => new MockResponse('', ['error' => 'Could not resolve host for ' . $url]),
                2 => new MockResponse("datafile E10_N50.rd5 not found\n", ['http_code' => 400]),
                default => new MockResponse('{"features": []}'),
            };
        });

        $routed = $this->client($http)->route('trekking', [$this->segment()], RoutingPreference::Hilly);

        // Das Ergebnis ist die Basis, als wäre nichts gewesen.
        $this->assertInstanceOf(RoutedSegment::class, $routed[0]);
        $this->assertSame(self::alternativeLongitude(0, false), $routed[0]->points[1]->longitude);
        $this->assertLoggedWithoutPlaces('warning', 3, 1);
        $this->assertContains('service-data', $this->logs[0]['context']['errors']);
        $this->assertContains('response', $this->logs[0]['context']['errors']);
        $this->assertStringNotContainsString('rd5', (string) json_encode($this->logs));
    }

    public function testOnceTheDeadlineHasPassedNoAlternativeIsAskedEither(): void
    {
        $http = new MockHttpClient(self::climb(0, [10, 20, 10]));

        try {
            (new BRouterClient($http, $this->logger(), self::URL, 0.0))->route('trekking', [$this->segment()], RoutingPreference::Hilly);
            $this->fail('Nach der Frist rechnet niemand.');
        } catch (SegmentRoutingException) {
        }

        $this->assertSame(0, $http->getRequestsCount());
        $this->assertLoggedWithoutPlaces('error', 1, 1);
        $this->assertSame(['deadline'], $this->logs[0]['context']['errors']);
    }

    public function testMountainbikeAsksASecondTimeWithStepsWhereThereIsNoWay(): void
    {
        $urls = [];
        $http = $this->sequence($urls, [self::noWay(), $this->geoJson([[10.41, 53.25, 10], [10.42, 53.26, 11]])]);

        $routed = $this->client($http)->route('mtb', [$this->segment()]);

        $this->assertCount(2, $urls);
        // Der erste Versuch ist, was er immer war; der zweite derselbe mit Treppen am Ende.
        $this->assertSame(self::URL . '/brouter?' . self::QUERY_HEAD . '&profile=mtb&alternativeidx=0&format=geojson', $urls[0]);
        $this->assertSame($urls[0] . '&profile:allow_steps=1', $urls[1]);
        $this->assertInstanceOf(RoutedSegment::class, $routed[0]);
        $this->assertFalse($routed[0]->failed);
        $this->assertCount(2, $routed[0]->points);
        $this->assertSame([], $this->logs);
    }

    public function testWithoutAWayInTheSecondAttemptTheSegmentStaysEmpty(): void
    {
        $urls = [];
        $http = $this->sequence($urls, [self::noWay(), self::noWay()]);

        $this->assertSame([null], $this->client($http)->route('mtb', [$this->segment()]));
        $this->assertCount(2, $urls);
        $this->assertSame([], $this->logs);
    }

    /**
     * @return iterable<string, array{string, RoutingPreference}>
     */
    public static function withoutSecondAttempt(): iterable
    {
        foreach (RoutingProfile::cases() as $profile) {
            if (RoutingProfile::Mountainbike !== $profile) {
                yield $profile->value => [$profile->value, RoutingPreference::Balanced];
            }
        }

        // Dort rechnet `shortest.brf`, das Radprofil wirkt nicht.
        yield 'mtb, kürzeste Strecke' => ['mtb', RoutingPreference::Shortest];
    }

    #[DataProvider('withoutSecondAttempt')]
    public function testOtherProfilesAndTheShortestWayAreAskedOnce(string $profile, RoutingPreference $preference): void
    {
        $urls = [];
        $http = $this->sequence($urls, [self::noWay(), $this->geoJson([[10.41, 53.25, 10], [10.42, 53.26, 11]])]);

        $this->assertSame([null], $this->client($http)->route($profile, [$this->segment()], $preference));
        $this->assertCount(1, $urls);
        $this->assertStringNotContainsString('allow_steps', $urls[0]);
        $this->assertSame([], $this->logs);
    }

    /**
     * @return iterable<string, array{MockResponse, bool}>
     */
    public static function outages(): iterable
    {
        yield 'innerer Fehler' => [new MockResponse('', ['http_code' => 500]), false];
        yield 'vom Dienst abgebrochen' => [new MockResponse("operation killed by thread-priority-watchdog after 2 seconds\n", ['http_code' => 400]), false];
        yield 'Rechenzeit' => [new MockResponse("operation timeout after 10 seconds\n", ['http_code' => 400]), true];
        yield 'Transportfehler' => [new MockResponse('', ['error' => 'Failed to connect']), false];
    }

    #[DataProvider('outages')]
    public function testAnOutageIsNotAskedAgainWithSteps(MockResponse $outage, bool $timedOut): void
    {
        $urls = [];
        // Zwei Abschnitte, damit der Aufruf als Ganzes nicht ausfällt.
        $http = $this->sequence($urls, [$outage, $this->geoJson([[10.41, 53.25, 10], [10.42, 53.26, 11]])]);

        $routed = $this->client($http)->route('mtb', [$this->segment(), $this->segment()]);

        $this->assertCount(2, $urls);
        $this->assertStringNotContainsString('allow_steps', implode(' ', $urls));
        $this->assertTrue($routed[0]?->failed);
        $this->assertSame($timedOut, $routed[0]->timedOut);
        $this->assertFalse($routed[1]?->failed);
        $this->assertLoggedWithoutPlaces($timedOut ? 'error' : 'warning', 1, 2);
    }

    public function testAFailedSecondAttemptLeavesTheSegmentUnanswered(): void
    {
        $urls = [];
        // Erst alle ersten Anfragen (A ohne Weg, B mit Weg), dann der zweite Versuch für A.
        $http = $this->sequence($urls, [
            self::noWay(),
            $this->geoJson([[10.41, 53.25, 10], [10.42, 53.26, 11]]),
            new MockResponse('', ['http_code' => 500]),
        ]);

        $routed = $this->client($http)->route('mtb', [$this->segment(), $this->segment()]);

        $this->assertCount(3, $urls);
        // Ausgefallen, nicht „kein Weg“: Der Editor darf es noch einmal versuchen.
        $this->assertTrue($routed[0]?->failed);
        $this->assertFalse($routed[0]->timedOut);
        $this->assertFalse($routed[1]?->failed);
        $this->assertLoggedWithoutPlaces('warning', 1, 2);
        $this->assertSame(['status-500'], $this->logs[0]['context']['errors']);
    }

    public function testWithOnlyOneSegmentAFailedSecondAttemptIsAFailedService(): void
    {
        $urls = [];
        $http = $this->sequence($urls, [self::noWay(), new MockResponse('', ['http_code' => 500])]);

        try {
            $this->client($http)->route('mtb', [$this->segment()]);
            $this->fail('Ohne Auskunft für den einzigen Abschnitt gilt der Dienst als ausgefallen.');
        } catch (SegmentRoutingException $exception) {
            $this->assertSame(BRouterClient::MESSAGE_FAILED, $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }

        $this->assertCount(2, $urls);
        $this->assertLoggedWithoutPlaces('error', 1, 1);
        $this->assertSame(['status-500'], $this->logs[0]['context']['errors']);
    }

    public function testASecondAttemptThatRunsOutOfTimeIsParkedLikeAnyOther(): void
    {
        $urls = [];
        $http = $this->sequence($urls, [self::noWay(), new MockResponse("operation timeout after 10 seconds\n", ['http_code' => 400])]);

        // Auch bei nur einem Abschnitt keine Ausnahme: Der Dienst hat geantwortet.
        $routed = $this->client($http)->route('mtb', [$this->segment()]);

        $this->assertCount(2, $urls);
        $this->assertTrue($routed[0]?->timedOut);
        $this->assertLoggedWithoutPlaces('error', 1, 1);
        $this->assertSame(['service-timeout'], $this->logs[0]['context']['errors']);
    }

    public function testSecondAttemptsNeverRunMoreAtOnceThanTheServiceHasThreads(): void
    {
        $events = [];
        $number = 0;
        $http = new MockHttpClient(function (string $method, string $url) use (&$events, &$number): MockResponse {
            $index = $number++;
            $events[] = 'gefragt ' . $index;
            $this->assertSame($index >= 5, str_contains($url, 'allow_steps'));

            return new MockResponse((static function () use (&$events, $index): \Generator {
                $events[] = 'gelesen ' . $index;

                yield "no track found at pass=0\n";
            })(), ['http_code' => 400]);
        });

        $routed = $this->client($http)->route('mtb', array_fill(0, 5, $this->segment()));

        $this->assertSame(array_fill(0, 5, null), $routed);
        $this->assertSame(10, $number);

        // Zu keiner Zeit sind mehr Anfragen unterwegs, als der Dienst Threads hat.
        $open = [];
        $most = 0;

        foreach ($events as $event) {
            [$what, $index] = explode(' ', $event);

            if ('gefragt' === $what) {
                $open[$index] = true;
            }

            $most = max($most, count($open));

            if ('gelesen' === $what) {
                unset($open[$index]);
            }
        }

        $this->assertSame(BRouterClient::PARALLEL, $most);
        // Die zweiten Versuche beginnen erst, wenn alle ersten gelesen sind.
        $this->assertSame(array_search('gefragt 5', $events, true), array_search('gelesen 4', $events, true) + 1);
        $this->assertSame([], $this->logs);
    }

    public function testOnceTheDeadlineHasPassedThereIsNoSecondAttempt(): void
    {
        $number = 0;
        // Die erste Antwort braucht länger, als die Frist des Aufrufs hergibt.
        $http = new MockHttpClient(function () use (&$number): MockResponse {
            ++$number;

            return new MockResponse((static function (): \Generator {
                usleep(300_000);

                yield "no track found at pass=0\n";
            })(), ['http_code' => 400]);
        });

        // Zwei Abschnitte, einer je Schub: Der zweite geht gar nicht mehr hinaus und macht den
        // Aufruf zu einem Teilausfall; für den ersten bleibt kein Rest für den zweiten Versuch.
        $client = new BRouterClient($http, $this->logger(), self::URL, 0.25, 1);

        try {
            $client->route('mtb', [$this->segment(), $this->segment()]);
            $this->fail('Ohne zweiten Versuch ist „kein Weg“ für mtb nicht belegt.');
        } catch (SegmentRoutingException) {
        }

        $this->assertSame(1, $number);
        $this->assertLoggedWithoutPlaces('error', 2, 2);
        $this->assertSame(['deadline'], $this->logs[0]['context']['errors']);
    }

    public function testManyMetersOfClimbRepeatOnlyTheBase(): void
    {
        $urls = [];
        // Die Basis ohne Weg, dann der zweite Versuch mit Treppen. Alternativen fragt niemand:
        // ohne Treppen gäbe es keine Basis für sie, und mit Treppen gilt das Ergebnis allein.
        $http = $this->sequence($urls, [self::noWay(), self::climb(0, [10, 20, 10])]);

        $routed = $this->client($http)->route('mtb', [$this->segment()], RoutingPreference::Hilly);

        $this->assertCount(2, $urls);
        $this->assertStringContainsString('&alternativeidx=0&', $urls[0]);
        $this->assertStringNotContainsString('allow_steps', $urls[0]);
        $this->assertSame($urls[0] . '&profile:allow_steps=1', $urls[1]);
        $this->assertInstanceOf(RoutedSegment::class, $routed[0]);
        $this->assertSame(self::alternativeLongitude(0, false), $routed[0]->points[1]->longitude);
        $this->assertSame([], $this->logs);
    }

    public function testAlternativesOfOtherSegmentsAreAskedWithoutSteps(): void
    {
        $urls = [];
        // Zwei Abschnitte: der erste ohne Weg (zweiter Versuch mit Treppen), der zweite mit Basis
        // und drei Alternativen. Die Treppen gelten nur für den zweiten Versuch.
        $http = $this->sequence($urls, [
            self::noWay(),
            self::climb(0, [10, 20, 10]),
            self::climb(0, [10, 10, 10]),
            self::climb(1, [10, 90, 10]),
            self::climb(2, [10, 30, 10]),
            self::climb(3, [10, 40, 10]),
        ]);

        $routed = $this->client($http)->route('mtb', [$this->segment(), $this->segment()], RoutingPreference::Hilly);

        $this->assertCount(6, $urls);
        $this->assertStringEndsWith('&alternativeidx=0&format=geojson&profile:allow_steps=1', $urls[2]);

        foreach ([0, 1, 3, 4, 5] as $number) {
            $this->assertStringNotContainsString('allow_steps', $urls[$number]);
        }

        // Der Abschnitt mit Treppen ist seine Basis; der andere wählt nach Anstieg.
        $this->assertInstanceOf(RoutedSegment::class, $routed[0]);
        $this->assertSame(self::alternativeLongitude(0, false), $routed[0]->points[1]->longitude);
        $this->assertInstanceOf(RoutedSegment::class, $routed[1]);
        $this->assertSame(self::alternativeLongitude(1, false), $routed[1]->points[1]->longitude);
        $this->assertSame([], $this->logs);
    }

    /**
     * @return iterable<string, array{RoutingPreference, string}>
     */
    public static function secondAttemptTails(): iterable
    {
        yield 'Angenehmste Strecke' => [RoutingPreference::Comfortable, '&profile:avoid_unsafe=1&profile:cycleroutes_pref=1&profile:allow_steps=1'];
        yield 'Wenig Höhenmeter' => [RoutingPreference::Flat, '&profile:uphillcost=200&profile:downhillcost=200&profile:allow_steps=1'];
    }

    #[DataProvider('secondAttemptTails')]
    public function testTheSecondAttemptKeepsTheParametersOfThePreference(RoutingPreference $preference, string $tail): void
    {
        $urls = [];
        $http = $this->sequence($urls, [self::noWay(), $this->geoJson([[10.41, 53.25, 10], [10.42, 53.26, 11]])]);

        $this->client($http)->route('mtb', [$this->segment()], $preference);

        $this->assertCount(2, $urls);
        $this->assertStringEndsWith('&format=geojson' . $tail, $urls[1]);
        $this->assertSame($urls[1], $urls[0] . '&profile:allow_steps=1');
        $this->assertStringNotContainsStringIgnoringCase('%3A', $urls[1]);
    }

    public function testSegmentsTheEndpointWouldRefuseGetNoSecondAttemptEither(): void
    {
        $urls = [];
        $http = $this->sequence($urls, []);
        $place = new RoutePoint(53.25, 10.41);

        $this->assertSame([null], $this->client($http)->route('mtb', [new SegmentRequest($place, $place)]));
        $this->assertSame([], $urls);
    }

    /**
     * Die Punkte der Anfrage, wie sie in der Adresse stehen: Länge vor Breite, Komma und Strich
     * kodiert. In Werten dekodiert BRouter das, in Schlüsseln nicht.
     */
    private const string QUERY_HEAD = 'lonlats=10.410000%2C53.250000%7C10.420000%2C53.260000';

    /**
     * Ein Dienst, der immer denselben Weg kennt und sich die Adressen merkt.
     *
     * @param list<string> $urls
     */
    private function recording(array &$urls): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url) use (&$urls): MockResponse {
            $urls[] = $url;

            return $this->geoJson([[10.41, 53.25, 10], [10.42, 53.26, 11]]);
        });
    }

    /**
     * Ein Dienst, der der Reihe nach antwortet und sich die Adressen merkt.
     *
     * @param list<string>       $urls
     * @param list<MockResponse> $responses
     */
    private function sequence(array &$urls, array $responses): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url) use (&$urls, $responses): MockResponse {
            $this->assertArrayHasKey(count($urls), $responses, 'Mehr Anfragen als erwartet.');
            $urls[] = $url;

            return $responses[count($urls) - 1];
        });
    }

    private static function noWay(): MockResponse
    {
        return new MockResponse("no track found at pass=0\n", ['http_code' => 400]);
    }

    /**
     * Ein Dienst, der je `alternativeidx` anders antwortet: mit einem Weg (Höhen, siehe
     * `climbs()`), mit 400 („kein Weg“) oder mit einem anderen Status.
     *
     * @param array<int, mixed> $candidates
     */
    private function alternatives(array $candidates): MockHttpClient
    {
        return new MockHttpClient(static function (string $method, string $url) use ($candidates): MockResponse {
            parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
            $alternative = (int) $query['alternativeidx'];
            $candidate = $candidates[$alternative];

            if (400 === $candidate) {
                return new MockResponse("no track found at pass=0\n", ['http_code' => 400]);
            }

            if (is_int($candidate)) {
                return new MockResponse('', ['http_code' => $candidate]);
            }

            return true === ($candidate[1] ?? null) ? self::climb($alternative, $candidate[0], true) : self::climb($alternative, $candidate);
        });
    }

    /**
     * Ein Weg von Anfang bis Ende des Abschnitts über einen Punkt in der Mitte, an dessen Länge
     * die Alternative zu erkennen ist. Mit Umweg liegt die Mitte rund 1,3 km abseits: Der Weg
     * ist dann gut doppelt so lang wie der gerade (1,3 km).
     *
     * @param array{float|int|null, float|int|null, float|int|null} $elevations
     */
    private static function climb(int $alternative, array $elevations, bool $detour = false): MockResponse
    {
        $point = static fn (float $longitude, float $latitude, float|int|null $elevation): array => null === $elevation ? [$longitude, $latitude] : [$longitude, $latitude, $elevation];

        return self::lineString([
            $point(10.41, 53.25, $elevations[0]),
            $point(self::alternativeLongitude($alternative, $detour), $detour ? 53.265 : 53.255, $elevations[1]),
            $point(10.42, 53.26, $elevations[2]),
        ]);
    }

    private static function alternativeLongitude(int $alternative, bool $detour): float
    {
        return round(($detour ? 10.40 : 10.415) + $alternative / 10000, 5);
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
