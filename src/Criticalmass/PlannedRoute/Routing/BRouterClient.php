<?php declare(strict_types=1);

namespace App\Criticalmass\PlannedRoute\Routing;

use App\Criticalmass\PlannedRoute\PlannedRouteEditor;
use App\Criticalmass\PlannedRoute\RoutePoint;
use App\Entity\PlannedRoute;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Rechnet Abschnitte über einen eigenen BRouter (https://github.com/abrensch/brouter),
 * der nur lokal erreichbar ist. `ROUTING_URL` ist dessen Adresse ohne Pfad, etwa
 * `http://127.0.0.1:17777`; leer heißt: kein Dienst.
 *
 * Die Schnittstelle des Dienstes (geprüft an Version 1.7.11, `RouteServer.java` und
 * `ServerHandler.java`): `GET /brouter?lonlats=<Länge>,<Breite>|<Länge>,<Breite>
 * &profile=<Name>&alternativeidx=0&format=geojson`. Die Antwort ist eine
 * FeatureCollection, der Verlauf steht in `features[0].geometry.coordinates` als
 * `[Länge, Breite, Höhe]` — die Höhe fehlt, wo der Dienst keine kennt. Findet er keinen
 * Weg (kein Weg in der Nähe, Insel, Rechenzeit `maxRunningTime` überschritten), antwortet
 * er mit 400 und einem Satz als Text, bei einem inneren Fehler mit 500 ohne Inhalt.
 *
 * Mit 400 meldet er aber **jede** Ausnahme seiner Rechnung (`RoutingEngine.logException()`),
 * auch die, die nichts mit dem Weg zu tun haben: eine vom Dienst abgebrochene Rechnung,
 * vollen Speicher, fehlende oder unlesbare Kartendateien. Die erkennt `refusal()` am
 * Anfang des Textes und führt sie als Ausfall — sonst sähe ein Dienst mit kaputten Karten
 * aus wie eine Gegend ohne Wege.
 *
 * Drei Dinge sind hier Absicht:
 *
 * - **Kein Wort über Orte.** Die Punkte reisen als GET-Parameter, und jede Ausnahme des
 *   HTTP-Clients nennt die Adresse samt Koordinaten. Deshalb wird hier alles abgefangen,
 *   nichts davon weitergereicht (auch nicht als `previous`) und nur Fehlerklasse und Dauer
 *   geloggt. Aus demselben Grund braucht die Klasse einen Client ohne eigenen Logger
 *   (`app.routing_http_client`): Der gewöhnliche schreibt jede Adresse ins Log.
 * - **Gleichzeitig, mit einer Frist für den ganzen Aufruf.** Bis zu `PARALLEL` Abschnitte
 *   laufen zugleich; jede Anfrage bekommt als `max_duration` nur noch, was von der Frist
 *   übrig ist (`timeout` allein wäre nur die Leerlaufzeit). Mehr als `PARALLEL` dürfen es
 *   nicht sein: BRouter bricht bei mehr Anfragen als Threads nach zwei Sekunden die
 *   älteste Rechnung ab. Die Grenze gilt hier nur innerhalb eines Aufrufs. Dass ein Konto
 *   nicht zwei Aufrufe zugleich rechnen lässt, regelt der Endpunkt mit einer Sperre
 *   (`PlannedRouteSegmentController`); rechnen mehrere Konten zugleich, braucht der Dienst
 *   je Konto `PARALLEL` Threads.
 * - **Ungepackt.** Ohne eigene Angabe bäte der HTTP-Client um gzip und packte selbst aus;
 *   die Größengrenze zählte dann die gepackten Bytes. Mit `Accept-Encoding: identity`
 *   packt BRouter nicht, und gezählt wird, was auch gelesen wird.
 * - **Nur was der Endpunkt auch annähme.** Abschnitte auf 0/0, außerhalb der Erde oder
 *   über der Entfernungsgrenze gehen gar nicht erst an den Dienst.
 */
final readonly class BRouterClient implements SegmentRouterInterface
{
    /**
     * So viele Abschnitte eines Aufrufs rechnet der Dienst zugleich. Er braucht mindestens
     * so viele Threads (`MAXTHREADS`), sonst bricht er laufende Rechnungen ab.
     */
    public const int PARALLEL = 4;

    /**
     * Frist für einen ganzen Aufruf in Sekunden. Sie liegt über der Rechenzeit, die der
     * Dienst sich selbst gibt (`maxRunningTime=10`): Sonst rechnete er weiter, nachdem
     * hier schon niemand mehr zuhört.
     */
    public const float DEADLINE_SECONDS = 12.0;

    public const string MESSAGE_UNAVAILABLE = 'Kein Routing-Dienst.';
    public const string MESSAGE_FAILED = 'Der Routing-Dienst hat nicht geantwortet.';

    private const string PATH = '/brouter';

    /** Für weniger lohnt keine Anfrage mehr. */
    private const float MIN_SECONDS = 0.1;

    /** 50 km Weg sind als GeoJSON samt Begleitdaten einige hundert Kilobyte. */
    private const int MAX_RESPONSE_BYTES = 4_000_000;

    /** So viel vom Text einer Absage (400) wird gelesen; die Sätze des Dienstes sind kürzer. */
    private const int REFUSAL_HEAD_BYTES = 200;

    /**
     * Absagen, die kein „kein Weg“ sind, und das Kennwort, unter dem sie im Log stehen.
     * Die Texte stammen aus BRouter 1.7.11: `RoutingEngine.java` (Abbruch durch den Dienst,
     * wenn mehr Verbindungen als Threads offen sind; Speichergrenze), `NodesCache.java`
     * und `PhysicalFile.java` (Kartendatei fehlt, ist unlesbar oder passt nicht zur
     * `lookups.dat`). „…-position not mapped in existing datafile“ gehört nicht dazu: Das
     * ist die gewöhnliche Auskunft, dass am Ort kein Weg liegt.
     */
    private const array OPERATIONAL_REFUSALS = [
        '/thread-priority-watchdog/' => 'service-killed',
        '/memory limit/' => 'service-memory',
        '/lookup version/' => 'service-data',
        '/error reading datafile/' => 'service-data',
        '/datafile \S+ not found/' => 'service-data',
    ];

    public function __construct(
        private HttpClientInterface $client,
        private LoggerInterface $logger,
        #[Autowire(env: 'ROUTING_URL')]
        private string $routingUrl,
        private float $deadlineSeconds = self::DEADLINE_SECONDS,
        private int $parallel = self::PARALLEL,
    ) {
    }

    public function isAvailable(): bool
    {
        return '' !== trim($this->routingUrl);
    }

    public function route(string $profile, array $segments): array
    {
        if (!$this->isAvailable() || null === RoutingProfile::tryFrom($profile)) {
            throw new SegmentRoutingException(self::MESSAGE_UNAVAILABLE);
        }

        $started = \hrtime(true);
        $endpoint = rtrim(trim($this->routingUrl), '/') . self::PATH;

        $routed = array_fill(0, count($segments), null);
        // Abschnitte, zu denen es eine Auskunft gibt: ein Weg oder „kein Weg“.
        $answered = 0;
        /** @var list<string> $failures Fehlerklassen, nie Meldungen */
        $failures = [];

        foreach (array_chunk($segments, max(1, $this->parallel), true) as $chunk) {
            $remaining = $this->deadlineSeconds - (\hrtime(true) - $started) / 1e9;
            $responses = [];

            // Erst alle Anfragen eines Schubs losschicken, dann lesen: So laufen sie zugleich.
            foreach ($chunk as $index => $segment) {
                if (!$segment->isRoutable()) {
                    ++$answered;

                    continue;
                }

                if ($remaining < self::MIN_SECONDS) {
                    $failures[] = 'deadline';

                    continue;
                }

                try {
                    $responses[$index] = $this->client->request('GET', $endpoint, [
                        'query' => [
                            'lonlats' => self::lonLats($segment),
                            'profile' => $profile,
                            'alternativeidx' => 0,
                            'format' => 'geojson',
                        ],
                        'timeout' => $remaining,
                        'max_duration' => $remaining,
                        'max_redirects' => 0,
                        // BRouter spricht nur HTTP/1.1 und schließt jede Verbindung. Ausdrücklich
                        // gesetzt, damit curl gar nicht erst versucht, eine Verbindung zu teilen.
                        'http_version' => '1.1',
                        // Ungepackt: Nur so zählt `on_progress` dieselben Bytes, die gelesen werden.
                        'headers' => ['Accept-Encoding' => 'identity'],
                        'on_progress' => static function (int $downloaded): void {
                            if ($downloaded > self::MAX_RESPONSE_BYTES) {
                                throw new \LengthException();
                            }
                        },
                    ]);
                } catch (\Throwable $exception) {
                    $failures[] = $exception::class;
                }
            }

            foreach ($responses as $index => $response) {
                try {
                    $status = $response->getStatusCode();

                    if (400 === $status) {
                        $refusal = $this->refusal($response);
                        $response->cancel();

                        if (null === $refusal) {
                            // Kein Weg für diesen Abschnitt.
                            ++$answered;
                        } else {
                            $failures[] = $refusal;
                        }

                        continue;
                    }

                    $points = 200 === $status ? self::points($response->getContent(false)) : null;

                    if (null === $points) {
                        $failures[] = 200 === $status ? 'response' : 'status-' . $status;
                        $response->cancel();

                        continue;
                    }

                    $routed[$index] = new RoutedSegment($points);
                    ++$answered;
                } catch (\Throwable $exception) {
                    $failures[] = $exception::class;
                    self::discard($response);
                }
            }
        }

        if ([] === $failures) {
            return $routed;
        }

        // Nur Klassen, Kennwörter und Zahlen: Die Meldungen der Ausnahmen nennen die Adresse
        // mit den Koordinaten, die Absagen des Dienstes seine Dateien.
        $context = [
            'errors' => array_values(array_unique($failures)),
            'failed' => count($failures),
            'segments' => count($segments),
            'duration_ms' => (int) round((\hrtime(true) - $started) / 1e6),
        ];

        if (0 === $answered) {
            $this->logger->error('Routing-Dienst antwortet nicht.', $context);

            throw new SegmentRoutingException(self::MESSAGE_FAILED);
        }

        $this->logger->warning('Routing-Dienst: Abschnitte nicht gerechnet.', $context);

        return $routed;
    }

    /**
     * Liest den Anfang einer Absage (400) und sagt, ob sie ein Betriebsfehler des Dienstes
     * ist: dann dessen Kennwort, sonst null („kein Weg“). Der Text selbst verlässt diese
     * Methode nicht — er nennt Dateien des Dienstes und gehört in kein Log.
     */
    private function refusal(ResponseInterface $response): ?string
    {
        $head = '';

        foreach ($this->client->stream($response) as $chunk) {
            $head .= $chunk->getContent();

            if (strlen($head) >= self::REFUSAL_HEAD_BYTES || $chunk->isLast()) {
                break;
            }
        }

        $head = substr($head, 0, self::REFUSAL_HEAD_BYTES);

        foreach (self::OPERATIONAL_REFUSALS as $pattern => $keyword) {
            if (1 === preg_match($pattern . 'i', $head)) {
                return $keyword;
            }
        }

        return null;
    }

    /**
     * BRouter erwartet Länge vor Breite. `%F` schreibt unabhängig von der Locale mit Punkt.
     */
    private static function lonLats(SegmentRequest $segment): string
    {
        return sprintf('%.6F,%.6F|%.6F,%.6F', $segment->from->longitude, $segment->from->latitude, $segment->to->longitude, $segment->to->latitude);
    }

    /**
     * Liest den Verlauf aus der GeoJSON-Antwort; null, wenn sie keiner ist. Geglaubt wird dem
     * Dienst nur, was sich prüfen lässt: Orte auf der Erde, Höhen im üblichen Rahmen.
     *
     * @return list<RoutePoint>|null
     */
    private static function points(string $body): ?array
    {
        if ('' === $body || strlen($body) > self::MAX_RESPONSE_BYTES) {
            return null;
        }

        try {
            $data = json_decode($body, true, 32, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        $features = is_array($data) ? ($data['features'] ?? null) : null;
        $feature = is_array($features) ? ($features[0] ?? null) : null;
        $geometry = is_array($feature) ? ($feature['geometry'] ?? null) : null;
        $coordinates = is_array($geometry) && 'LineString' === ($geometry['type'] ?? null) ? ($geometry['coordinates'] ?? null) : null;

        if (!is_array($coordinates) || !array_is_list($coordinates)
            || count($coordinates) < 2 || count($coordinates) > PlannedRoute::MAX_POINTS) {
            return null;
        }

        $points = [];

        foreach ($coordinates as $coordinate) {
            $longitude = is_array($coordinate) ? ($coordinate[0] ?? null) : null;
            $latitude = is_array($coordinate) ? ($coordinate[1] ?? null) : null;
            $elevation = is_array($coordinate) ? ($coordinate[2] ?? null) : null;

            if ((!is_int($longitude) && !is_float($longitude)) || (!is_int($latitude) && !is_float($latitude))
                || !SegmentRequest::isPlace((float) $latitude, (float) $longitude)) {
                return null;
            }

            $known = (is_int($elevation) || is_float($elevation))
                && $elevation >= PlannedRouteEditor::MIN_ELEVATION && $elevation <= PlannedRouteEditor::MAX_ELEVATION;

            $points[] = new RoutePoint((float) $latitude, (float) $longitude, $known ? round((float) $elevation, 1) : null);
        }

        return $points;
    }

    private static function discard(ResponseInterface $response): void
    {
        try {
            $response->cancel();
        } catch (\Throwable) {
            // Schon erledigt.
        }
    }
}
