<?php declare(strict_types=1);

namespace App\Criticalmass\PlannedRoute\Routing;

use App\Criticalmass\PlannedRoute\RouteGeometry;
use App\Criticalmass\PlannedRoute\RoutePoint;
use App\Entity\PlannedRoute;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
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
 * Weg (kein Weg in der Nähe, Insel), antwortet
 * er mit 400 und einem Satz als Text, bei einem inneren Fehler mit 500 ohne Inhalt.
 *
 * Die Streckenführung (`RoutingPreference`) ändert daran drei Dinge, alle aus der festen
 * Tabelle des Enums: `profile` wird bei der kürzesten Strecke `shortest`; Variablen des
 * Profils hängen als `&profile:<name>=<wert>` hinter `format` — mit wörtlichem Doppelpunkt,
 * `profile%3A…` überliest der Dienst still und liefert die Standardroute; und bei „Viele
 * Höhenmeter“ wird jeder Abschnitt mit `alternativeidx` 0 bis 3 gefragt. Aus diesen
 * Kandidaten wählt `climbiest()`: Alternative 0 ist die Basis und Pflicht, von den übrigen
 * gewinnt der größte Anstieg, sofern er über dem der Basis liegt und der Weg höchstens
 * `MAX_DETOUR_FACTOR`-mal so lang ist. „Ausgewogen“ fragt Byte für Byte wie zuvor.
 *
 * Die Alternativen kommen **nach** der Basis, nicht mit ihr. Für `alternativeidx=n` rechnet
 * der Dienst alle Wege von 0 bis n hintereinander, und seine eigene Grenze (`maxRunningTime`)
 * gilt je Weg, nicht für die Anfrage: Auf einem langen Bergabschnitt antwortete Alternative 3
 * erst nach 14 s (nachgemessen), also nach der Frist hier, und rechnete weiter, als niemand
 * mehr zuhörte. Deshalb misst der Client die Basis und fragt eine Alternative nur, wenn ihre
 * geschätzte Rechenzeit (n × `ALTERNATIVE_COST` × Basis) in den Rest der Frist passt.
 * Ohne Weg oder ohne Antwort für die Basis wird keine Alternative gefragt.
 *
 * **Ein Weg, der nicht am Ort ankommt, ist keiner.** Der Dienst zieht jeden Punkt auf den
 * nächsten Weg, den er findet — bei einem Punkt im Wasser auch über Kilometer, und antwortet
 * mit 200. Liegt Anfang oder Ende der Antwort weiter als `MAX_SNAP_METERS` vom gefragten
 * Punkt, gilt der Abschnitt als „kein Weg“ (`reaches()`); sonst hinge der Editor eine
 * kilometerlange Gerade an.
 *
 * Ein zweiter Versuch folgt, wo `RoutingPreference::fallbackParameters()` Variablen nennt
 * (heute nur `mtb`: `mtb.brf` verbietet Treppen, mit `allow_steps=1` findet es an manchen
 * Stellen erst einen Weg). Gefragt wird nur nach echtem „kein Weg“ der Basis — nie nach
 * einem Ausfall oder abgelaufener Rechenzeit —, genau einmal, nur `alternativeidx` 0, mit
 * denselben Variablen plus denen des zweiten Versuchs am Ende. Sein Ergebnis gilt allein:
 * Bei „Viele Höhenmeter“ ist es die Basis mit Treppen, ohne Auswahl nach Anstieg, denn die
 * Alternativen des ersten Durchgangs sind eine andere Rechnung. Scheitert er an Frist oder
 * Dienst, ist der Abschnitt ausgefallen, nicht „ohne Weg“.
 *
 * Mit 400 meldet er aber **jede** Ausnahme seiner Rechnung (`RoutingEngine.logException()`),
 * auch die, die nichts mit dem Weg zu tun haben: eine vom Dienst abgebrochene Rechnung,
 * vollen Speicher, fehlende oder unlesbare Kartendateien. Die erkennt `refusal()` am
 * Anfang des Textes und führt sie als Ausfall — sonst sähe ein Dienst mit kaputten Karten
 * aus wie eine Gegend ohne Wege.
 *
 * Eine davon ist kein Ausfall des Dienstes: die überschrittene Rechenzeit (`maxRunningTime`,
 * „timeout after“). Der Dienst hat geantwortet, nur nicht mit einem Weg. Der Abschnitt kommt
 * als `RoutedSegment::timedOut()` zurück und zählt als beantwortet — auch wenn es allen
 * Abschnitten eines Aufrufs so geht, gibt es keine Ausnahme. Sonst fragte der Editor von
 * selbst erneut, und eine aussichtslose Rechnung liefe dreimal.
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
     * Dienst sich für einen Weg gibt (`maxRunningTime=10`): So kommt seine eigene Absage an,
     * bevor hier niemand mehr zuhört. Für Alternativen gilt das nicht — der Dienst rechnet
     * für sie mehrere Wege hintereinander —, deshalb werden sie nur gefragt, wenn sie in die
     * Frist passen (`ALTERNATIVE_COST`).
     */
    public const float DEADLINE_SECONDS = 12.0;

    /**
     * Geschätzte Rechenzeit von `alternativeidx=n` als Vielfaches der Basis: n-mal dieser Wert.
     * Gemessen am echten Dienst (45 km Luftlinie in den Alpen): `mtb` Basis 3,2 s, Alternative
     * 1 bis 3 nach 6,8 s, 10,4 s und 14,4 s; `trekking` Basis 2,3 s, Alternative 1 und 2 nach
     * 6,8 s und 13,5 s — je Alternative also das 2,1- bis 3-Fache der Basis. Gerechnet wird mit
     * dem oberen Ende: Lieber fehlt ein Kandidat, als dass eine Rechnung die Frist überläuft.
     */
    public const float ALTERNATIVE_COST = 3.0;

    /**
     * So weit darf die Antwort des Dienstes von einem gefragten Punkt entfernt beginnen
     * oder enden. Darüber ist der Punkt nicht am Wegenetz (Wasser, Sperrgebiet) und der
     * Abschnitt ohne Weg.
     */
    public const float MAX_SNAP_METERS = 500.0;

    /**
     * „Viele Höhenmeter“: So viel länger als die gewöhnliche Route darf ein Kandidat mit
     * mehr Anstieg höchstens sein.
     */
    public const float MAX_DETOUR_FACTOR = 1.5;

    public const string MESSAGE_UNAVAILABLE = 'Kein Routing-Dienst.';
    public const string MESSAGE_FAILED = 'Der Routing-Dienst hat nicht geantwortet.';

    private const string PATH = '/brouter';

    /** Für weniger lohnt keine Anfrage mehr. */
    private const float MIN_SECONDS = 0.1;

    /** 50 km Weg sind als GeoJSON samt Begleitdaten einige hundert Kilobyte. */
    private const int MAX_RESPONSE_BYTES = 4_000_000;

    /** So viel vom Text einer Absage (400) wird gelesen; die Sätze des Dienstes sind kürzer. */
    private const int REFUSAL_HEAD_BYTES = 200;

    /** Kennwort der abgelaufenen Rechenzeit des Dienstes, im Log und in der Auswahl. */
    private const string TIMEOUT = 'service-timeout';

    /**
     * Absagen, die kein „kein Weg“ sind, und das Kennwort, unter dem sie im Log stehen.
     * Die Texte stammen aus BRouter 1.7.11: `RoutingEngine.java` (Abbruch durch den Dienst,
     * wenn mehr Verbindungen als Threads offen sind; Speichergrenze), `NodesCache.java`
     * und `PhysicalFile.java` (Kartendatei fehlt, ist unlesbar oder passt nicht zur
     * `lookups.dat`). „…-position not mapped in existing datafile“ gehört nicht dazu: Das
     * ist die gewöhnliche Auskunft, dass am Ort kein Weg liegt. „<operation> timeout after
     * <n> seconds“ (`RoutingEngine.java`) ist die abgelaufene Rechenzeit des Dienstes; die
     * Absage des Watchdogs („killed by thread-priority-watchdog after“) trifft das Muster nicht.
     */
    private const array OPERATIONAL_REFUSALS = [
        '/timeout after/' => self::TIMEOUT,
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

    public function route(string $profile, array $segments, RoutingPreference $preference = RoutingPreference::DEFAULT): array
    {
        $routingProfile = RoutingProfile::tryFrom($profile);

        if (!$this->isAvailable() || null === $routingProfile) {
            throw new SegmentRoutingException(self::MESSAGE_UNAVAILABLE);
        }

        $started = \hrtime(true);
        $endpoint = rtrim(trim($this->routingUrl), '/') . self::PATH;

        // Alles, was neben den Punkten in der Adresse steht, kommt aus dem Enum.
        $brouterProfile = $preference->brouterProfile($routingProfile);
        $parameters = [];

        foreach ($preference->parameters($routingProfile) as $name => $value) {
            $parameters['profile:' . $name] = $value;
        }

        // Abschnitte, zu denen es ohne Anfrage eine Auskunft gibt: kein Weg.
        $answered = 0;
        /** @var list<array{int, int, float}> $jobs Abschnitt, `alternativeidx` und nötige Sekunden, eine Anfrage je Eintrag */
        $jobs = [];

        foreach ($segments as $index => $segment) {
            if (!$segment->isRoutable()) {
                ++$answered;

                continue;
            }

            // Zuerst nur die Basis; Alternativen folgen, wenn feststeht, wie lange sie braucht.
            $jobs[] = [$index, 0, 0.0];
        }

        /** @var array<int, array<int, list<RoutePoint>>> $candidates Verläufe je Abschnitt und Alternative */
        $candidates = [];
        /** @var array<int, true> $noWay Abschnitte, deren Basis „kein Weg“ meldet */
        $noWay = [];
        /** @var array<int, array<int, string>> $failed Fehlerklassen je Abschnitt und Alternative, nie Meldungen */
        $failed = [];
        /** @var array<int, float> $took Sekunden, nach denen die Basis eines Abschnitts da war */
        $took = [];

        $this->ask($endpoint, $segments, $jobs, $brouterProfile, $parameters, $started, $candidates, $noWay, $failed, $took);

        // „Viele Höhenmeter“: die Alternativen der Abschnitte, deren Basis ein Weg ist, der auch
        // ankommt. Vor dem zweiten Versuch gemerkt — dessen Ergebnis gilt allein.
        /** @var list<array{int, int, float}> $alternatives */
        $alternatives = [];

        foreach ($candidates as $index => $found) {
            if (!isset($found[0], $took[$index]) || !self::reaches($segments[$index], $found[0])) {
                continue;
            }

            for ($alternative = 1; $alternative < $preference->alternatives(); ++$alternative) {
                $alternatives[] = [$index, $alternative, $alternative * self::ALTERNATIVE_COST * $took[$index]];
            }
        }

        // Zweiter Versuch, wo das Profil mit anderen Variablen einen Weg finden kann (`mtb` mit
        // Treppen) — nur nach echtem „kein Weg“ der Basis, als eigene Schübe nach allen ersten
        // und mit dem Rest derselben Frist.
        $fallback = $preference->fallbackParameters($routingProfile);

        if ([] !== $fallback && [] !== $noWay) {
            $again = array_map(static fn (int $index): array => [$index, 0, 0.0], array_keys($noWay));

            // Was der zweite Versuch sagt, gilt allein: Die alte Auskunft „kein Weg“ fällt weg.
            // Alternativen bekommt so ein Abschnitt nicht — sie wären ohne Treppen gerechnet.
            $noWay = [];
            $steps = $parameters;

            foreach ($fallback as $name => $value) {
                $steps['profile:' . $name] = $value;
            }

            $this->ask($endpoint, $segments, $again, $brouterProfile, $steps, $started, $candidates, $noWay, $failed, $took);
        }

        if ([] !== $alternatives) {
            $this->ask($endpoint, $segments, $alternatives, $brouterProfile, $parameters, $started, $candidates, $noWay, $failed, $took);
        }

        // Ausgewählt wird erst jetzt: Welche Alternative gewinnt, hängt an der Basis.
        $routed = array_fill(0, count($segments), null);
        /** @var list<string> $failures Abschnitte ohne Auskunft */
        $failures = [];
        /** @var list<string> $spare ausgefallene Alternativen von Abschnitten, die trotzdem einen Weg haben */
        $spare = [];

        foreach ($segments as $index => $segment) {
            if (isset($candidates[$index][0])) {
                ++$answered;

                // Der Dienst hat einen Weg, aber nicht hier: kein Weg für diesen Abschnitt.
                if (!self::reaches($segment, $candidates[$index][0])) {
                    continue;
                }

                $routed[$index] = new RoutedSegment(self::climbiest($candidates[$index]));
                array_push($spare, ...array_values($failed[$index] ?? []));
            } elseif (isset($noWay[$index])) {
                ++$answered;
            } elseif (self::TIMEOUT === ($failed[$index][0] ?? null)) {
                // Der Dienst hat geantwortet, nur nicht mit einem Weg: kein Ausfall des Ganzen.
                $failures[] = self::TIMEOUT;
                $routed[$index] = RoutedSegment::timedOut();
                ++$answered;
            } elseif (isset($failed[$index][0])) {
                // Ohne Basis zählt kein Kandidat: Der Längendeckel hätte keinen Bezug.
                $failures[] = $failed[$index][0];
                // Kein „kein Weg“: Der Editor darf es noch einmal versuchen.
                $routed[$index] = RoutedSegment::unanswered();
            }
        }

        // Nur Klassen, Kennwörter und Zahlen: Die Meldungen der Ausnahmen nennen die Adresse
        // mit den Koordinaten, die Absagen des Dienstes seine Dateien.
        $context = static fn (array $errors): array => [
            'errors' => array_values(array_unique($errors)),
            'failed' => count($errors),
            'segments' => count($segments),
            'duration_ms' => (int) round((\hrtime(true) - $started) / 1e6),
        ];

        if ([] === $failures) {
            if ([] !== $spare) {
                $this->logger->warning('Routing-Dienst: Alternativen nicht gerechnet.', $context($spare));
            }

            return $routed;
        }

        if (0 === $answered) {
            $this->logger->error('Routing-Dienst antwortet nicht.', $context($failures));

            throw new SegmentRoutingException(self::MESSAGE_FAILED);
        }

        // Die abgelaufene Rechenzeit soll auch dort im Log ankommen, wo Warnungen verworfen werden.
        $this->logger->log(
            in_array(self::TIMEOUT, $failures, true) ? LogLevel::ERROR : LogLevel::WARNING,
            'Routing-Dienst: Abschnitte nicht gerechnet.',
            $context($failures),
        );

        return $routed;
    }

    /**
     * Schickt die Anfragen in Schüben zu höchstens `$this->parallel` hinaus und trägt ein, was
     * zurückkommt. Danach hat jede Anfrage genau einen Eintrag: einen Verlauf in `$candidates`,
     * eine Fehlerklasse in `$failed` oder — nur für `alternativeidx` 0 — „kein Weg“ in `$noWay`;
     * eine Alternative ohne Weg hat keinen.
     *
     * @param list<SegmentRequest>                     $segments
     * @param list<array{int, int, float}>             $jobs       Abschnitt, `alternativeidx` und die Sekunden, die von der Frist
     *                                                             mindestens übrig sein müssen (sonst `deadline`, ohne Anfrage)
     * @param array<string, string>                    $parameters fertige `profile:…`-Schlüssel, in dieser Reihenfolge hinter `format`
     * @param array<int, array<int, list<RoutePoint>>> $candidates
     * @param array<int, true>                         $noWay
     * @param array<int, array<int, string>>           $failed
     * @param array<int, float>                        $took       Sekunden seit Beginn des Schubs, nach denen die Basis gelesen war
     *
     * @param-out array<int, array<int, list<RoutePoint>>> $candidates
     * @param-out array<int, true>                         $noWay
     * @param-out array<int, array<int, string>>           $failed
     * @param-out array<int, float>                        $took
     */
    private function ask(string $endpoint, array $segments, array $jobs, string $brouterProfile, array $parameters, int|float $started, array &$candidates, array &$noWay, array &$failed, array &$took): void
    {
        foreach (array_chunk($jobs, max(1, $this->parallel)) as $chunk) {
            $sent = \hrtime(true);
            $remaining = $this->deadlineSeconds - ($sent - $started) / 1e9;
            $responses = [];

            // Erst alle Anfragen eines Schubs losschicken, dann lesen: So laufen sie zugleich.
            foreach ($chunk as $job => [$index, $alternative, $needed]) {
                // Was absehbar nicht fertig wird, geht nicht hinaus: Der Dienst rechnete es zu Ende.
                if ($remaining < max(self::MIN_SECONDS, $needed)) {
                    $failed[$index][$alternative] = 'deadline';

                    continue;
                }

                try {
                    $responses[$job] = $this->client->request('GET', $endpoint, [
                        'query' => [
                            'lonlats' => self::lonLats($segments[$index]),
                            'profile' => $brouterProfile,
                            'alternativeidx' => $alternative,
                            'format' => 'geojson',
                            ...$parameters,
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
                    $failed[$index][$alternative] = $exception::class;
                }
            }

            foreach ($responses as $job => $response) {
                [$index, $alternative] = $chunk[$job];

                try {
                    $status = $response->getStatusCode();

                    if (400 === $status) {
                        $refusal = $this->refusal($response);
                        $response->cancel();

                        if (null !== $refusal) {
                            $failed[$index][$alternative] = $refusal;
                        } elseif (0 === $alternative) {
                            // Kein Weg für diesen Abschnitt. Eine Alternative ohne Weg fehlt nur.
                            $noWay[$index] = true;
                        }

                        continue;
                    }

                    $points = 200 === $status ? self::points($response->getContent(false)) : null;

                    if (null === $points) {
                        $failed[$index][$alternative] = 200 === $status ? 'response' : 'status-' . $status;
                        $response->cancel();

                        continue;
                    }

                    $candidates[$index][$alternative] = $points;

                    if (0 === $alternative) {
                        $took[$index] = (\hrtime(true) - $sent) / 1e9;
                    }
                } catch (\Throwable $exception) {
                    $failed[$index][$alternative] = $exception::class;
                    self::discard($response);
                }
            }
        }
    }

    /**
     * Wählt unter den Kandidaten eines Abschnitts den mit dem größten Anstieg. Alternative 0
     * ist die Basis und bleibt, solange keine andere strikt mehr Anstieg hat; bei Gleichstand
     * gewinnt der kleinere Index. Wer mehr als `MAX_DETOUR_FACTOR`-mal so lang ist wie die
     * Basis, scheidet aus. Ohne Höhen zählt der Anstieg als 0.
     *
     * Länge und Anstieg rechnet `RouteGeometry` wie beim Speichern — nicht BRouters
     * `filtered ascend`, sonst entschiede hier ein anderes Maß, als die Route später zeigt.
     *
     * @param array<int, list<RoutePoint>> $candidates Verläufe je `alternativeidx`, 0 ist vorhanden
     *
     * @return list<RoutePoint>
     */
    private static function climbiest(array $candidates): array
    {
        $best = $candidates[0];

        if (1 === count($candidates)) {
            return $best;
        }

        $bestGain = RouteGeometry::elevationGain($best) ?? 0.0;
        $maxKm = RouteGeometry::distanceKm($best) * self::MAX_DETOUR_FACTOR;
        ksort($candidates);

        foreach ($candidates as $alternative => $points) {
            if (0 === $alternative || RouteGeometry::distanceKm($points) > $maxKm) {
                continue;
            }

            $gain = RouteGeometry::elevationGain($points) ?? 0.0;

            if ($gain > $bestGain) {
                $best = $points;
                $bestGain = $gain;
            }
        }

        return $best;
    }

    /**
     * Ob der Weg dort beginnt und endet, wo gefragt wurde — bis auf das Stück, um das der
     * Dienst einen Punkt aufs Wegenetz zieht.
     *
     * @param list<RoutePoint> $points
     */
    private static function reaches(SegmentRequest $segment, array $points): bool
    {
        return RouteGeometry::meters($segment->from, $points[0]) <= self::MAX_SNAP_METERS
            && RouteGeometry::meters($segment->to, $points[count($points) - 1]) <= self::MAX_SNAP_METERS;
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

            $known = (is_int($elevation) || is_float($elevation)) && RoutePoint::isElevation((float) $elevation);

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
