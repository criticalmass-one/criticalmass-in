<?php declare(strict_types=1);

namespace App\Criticalmass\PlaceSuggest;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\PruneableInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Ortsvorschläge von Photon (https://github.com/komoot/photon), dem Suchdienst auf
 * OpenStreetMap-Daten, der Vorschläge beim Tippen ausdrücklich erlaubt — Nominatim
 * verbietet sie. `PLACE_SUGGEST_URL` ist die ganze Adresse der Schnittstelle, etwa
 * `https://photon.komoot.io/api/`; leer heißt: kein Dienst.
 *
 * Die Schnittstelle (geprüft am 28.12.2026 an photon.komoot.io):
 * `GET <Adresse>?q=<Text>&limit=<n>&lang=de[&lat=<Breite>&lon=<Länge>]`. Die Antwort ist
 * eine GeoJSON-FeatureCollection; je Treffer steht der Ort in `geometry.coordinates` als
 * `[Länge, Breite]`, in `properties` stehen `name`, `street`, `housenumber`, `postcode`,
 * `city`, `district`, `county`, `state`, `country`, `osm_type`, `osm_id` und bei Flächen
 * `extent` als `[West, Nord, Ost, Süd]` — jedes Feld kann fehlen. Ohne Treffer ist
 * `features` leer, ohne `q` antwortet der Dienst mit 400.
 *
 * Was hier Absicht ist:
 *
 * - **Kein Wort über die Suche.** Der Text reist als GET-Parameter, und jede Ausnahme des
 *   HTTP-Clients nennt die Adresse. Deshalb wird alles abgefangen, nichts weitergereicht
 *   (auch nicht als `previous`) und nur Fehlerklasse und Dauer geloggt. Der Client ist der
 *   ohne eigenen Logger (`app.routing_http_client`).
 * - **Der Dienst sieht wenig.** Er bekommt den Text und die Kartenmitte auf rund einen
 *   Kilometer (`PlaceQuery`), als Absender diesen Server — nicht den Browser.
 * - **Nichts wird ungeprüft übernommen.** Texte werden von Steuerzeichen befreit und
 *   gekürzt, Zahlen auf ihren Bereich geprüft; die Antwort ist reiner Text, die Oberfläche
 *   setzt ihn als Text ein.
 * - **Kurzes Gedächtnis.** Dieselbe Anfrage (Text ohne Groß-/Kleinschreibung, gerundete
 *   Mitte) wird zehn Minuten lang nicht noch einmal gestellt. Der Schlüssel ist ein HMAC,
 *   der Suchbegriff steht nirgends. Die Treffer verraten, wonach gesucht wurde, und stehen
 *   deshalb verschlüsselt im Eintrag (`seal()`): Der Schlüssel dazu entsteht aus der Anfrage
 *   selbst und wird nicht gespeichert. Wer die Datei oder eine Sicherung davon liest, sieht
 *   ohne Suchtext und Geheimnis der Anwendung nichts — auch nicht in einem Eintrag, der
 *   abgelaufen noch liegt. Abgelaufenes räumt jede neue Anfrage weg; nach der letzten Suche
 *   eines Tages bleibt es bis zur nächsten oder bis `cache:pool:prune` liegen. Fehler werden
 *   nicht gemerkt.
 * - **Mehr fragen, als gezeigt wird.** Photon führt Bahnhöfe und Plätze oft mehrfach;
 *   gleiche Einträge fallen zusammen, und es bleiben trotzdem bis zu fünf.
 */
final readonly class PhotonPlaceSuggester implements PlaceSuggesterInterface
{
    /** Frist für die ganze Anfrage in Sekunden: Wer tippt, wartet nicht länger. */
    public const float DEADLINE_SECONDS = 3.0;

    public const int CACHE_SECONDS = 600;

    public const int LABEL_MAX_LENGTH = 80;
    public const int DETAIL_MAX_LENGTH = 140;

    /** So viele Treffer werden erfragt; nach dem Zusammenlegen bleiben höchstens `MAX_PLACES`. */
    private const int ASKED = 10;

    /** Breitere Ausdehnungen (in Längengraden) gelten als Fläche über die Datumsgrenze. */
    private const float MAX_BOUNDS_WIDTH = 180.0;

    /** Zehn Treffer sind wenige Kilobyte. */
    private const int MAX_RESPONSE_BYTES = 200_000;

    private const string CACHE_PREFIX = 'place.';

    /** Verfahren, mit dem die Treffer im Zwischenspeicher verschlüsselt sind. */
    private const string CIPHER = 'aes-256-gcm';
    private const int NONCE_BYTES = 12;
    private const int TAG_BYTES = 16;

    public function __construct(
        #[Autowire(service: 'app.routing_http_client')]
        private HttpClientInterface $client,
        private LoggerInterface $logger,
        #[Autowire(service: 'cache.place_suggest')]
        private CacheItemPoolInterface $cache,
        #[Autowire(env: 'PLACE_SUGGEST_URL')]
        private string $url,
        #[Autowire('%kernel.secret%')]
        private string $secret,
    ) {
    }

    public function isAvailable(): bool
    {
        return 1 === preg_match('#^https?://#i', trim($this->url));
    }

    public function suggest(PlaceQuery $query): array
    {
        if (!$this->isAvailable()) {
            throw new PlaceSuggestException();
        }

        $item = $this->cache->getItem(self::CACHE_PREFIX . hash_hmac('sha256', $query->signature(), $this->secret));
        $remembered = $item->isHit() ? self::remembered($this->open($item->get(), $query)) : null;

        if (null !== $remembered) {
            return $remembered;
        }

        $places = $this->ask($query);

        $sealed = $this->seal(array_map(static fn (PlaceSuggestion $place): array => $place->toArray(), $places), $query);

        // Ohne Verschlüsselung wird nichts gemerkt.
        if (null !== $sealed) {
            $item->set($sealed);
            $item->expiresAfter(self::CACHE_SECONDS);
            $this->cache->save($item);
        }

        // Abgelaufene Einträge blieben im Dateisystem sonst liegen. Jede neue Anfrage räumt
        // sie weg: Der Pool hält nur, was in zehn Minuten gesucht wurde, der Durchgang ist kurz.
        if ($this->cache instanceof PruneableInterface) {
            $this->cache->prune();
        }

        return $places;
    }

    /**
     * Verschlüsselt die Treffer für den Zwischenspeicher; null, wenn es nicht geht.
     *
     * @param list<array<string, mixed>> $rows
     */
    private function seal(array $rows, PlaceQuery $query): ?string
    {
        try {
            $nonce = random_bytes(self::NONCE_BYTES);
            $tag = '';
            $cipher = openssl_encrypt(json_encode($rows, \JSON_THROW_ON_ERROR), self::CIPHER, $this->sealKey($query), \OPENSSL_RAW_DATA, $nonce, $tag, '', self::TAG_BYTES);
        } catch (\Throwable) {
            return null;
        }

        return false === $cipher || self::TAG_BYTES !== strlen($tag) ? null : base64_encode($nonce . $tag . $cipher);
    }

    /**
     * Liest einen Eintrag des Zwischenspeichers; null bei allem, was sich mit dem Schlüssel
     * dieser Anfrage nicht öffnen lässt (auch Einträge aus der Zeit ohne Verschlüsselung).
     */
    private function open(mixed $sealed, PlaceQuery $query): mixed
    {
        $raw = is_string($sealed) ? base64_decode($sealed, true) : false;

        if (false === $raw || strlen($raw) <= self::NONCE_BYTES + self::TAG_BYTES) {
            return null;
        }

        try {
            $plain = openssl_decrypt(
                substr($raw, self::NONCE_BYTES + self::TAG_BYTES),
                self::CIPHER,
                $this->sealKey($query),
                \OPENSSL_RAW_DATA,
                substr($raw, 0, self::NONCE_BYTES),
                substr($raw, self::NONCE_BYTES, self::TAG_BYTES),
            );

            return false === $plain ? null : json_decode($plain, true, 8, \JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Der Schlüssel zu den Treffern einer Anfrage: aus Suchtext, gerundeter Mitte und dem
     * Geheimnis der Anwendung, mit anderem Vorsatz als der Name des Eintrags. Gespeichert
     * wird er nirgends.
     */
    private function sealKey(PlaceQuery $query): string
    {
        return hash_hmac('sha256', "seal\0" . $query->signature(), $this->secret, true);
    }

    /**
     * @return list<PlaceSuggestion>
     *
     * @throws PlaceSuggestException
     */
    private function ask(PlaceQuery $query): array
    {
        $started = \hrtime(true);
        $parameters = ['q' => $query->text, 'limit' => self::ASKED, 'lang' => 'de'];

        if (null !== $query->latitude && null !== $query->longitude) {
            // `%F` schreibt unabhängig von der Locale mit Punkt.
            $parameters['lat'] = sprintf('%.2F', $query->latitude);
            $parameters['lon'] = sprintf('%.2F', $query->longitude);
        }

        $response = null;
        $places = null;
        $error = 'response';

        try {
            $response = $this->client->request('GET', trim($this->url), [
                'query' => $parameters,
                'timeout' => self::DEADLINE_SECONDS,
                'max_duration' => self::DEADLINE_SECONDS,
                'max_redirects' => 0,
                // Ungepackt: Nur so zählt `on_progress` dieselben Bytes, die gelesen werden.
                'headers' => ['Accept' => 'application/json', 'Accept-Encoding' => 'identity'],
                'on_progress' => static function (int $downloaded): void {
                    if ($downloaded > self::MAX_RESPONSE_BYTES) {
                        throw new \LengthException();
                    }
                },
            ]);

            $status = $response->getStatusCode();

            if (200 === $status) {
                $places = self::places($response->getContent(false));
            } else {
                $error = 'status-' . $status;
                $response->cancel();
            }
        } catch (\Throwable $exception) {
            $error = $exception::class;

            try {
                $response?->cancel();
            } catch (\Throwable) {
                // Schon erledigt.
            }
        }

        if (null === $places) {
            // Nur Klasse oder Kennwort und die Dauer: Die Meldung der Ausnahme nennt die
            // Adresse und damit den Suchbegriff.
            $this->logger->warning('Ortsvorschläge: Der Dienst hat nicht geantwortet.', [
                'error' => $error,
                'duration_ms' => (int) round((\hrtime(true) - $started) / 1e6),
            ]);

            throw new PlaceSuggestException();
        }

        return $places;
    }

    /**
     * Liest die Treffer aus der Antwort; null, wenn sie keine FeatureCollection ist. Ein
     * einzelner unbrauchbarer Treffer fällt nur weg.
     *
     * @return list<PlaceSuggestion>|null
     */
    private static function places(string $body): ?array
    {
        if ('' === $body || strlen($body) > self::MAX_RESPONSE_BYTES) {
            return null;
        }

        try {
            $data = json_decode($body, true, 16, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        $features = is_array($data) ? ($data['features'] ?? null) : null;

        if (!is_array($features) || !array_is_list($features)) {
            return null;
        }

        $places = [];
        $seen = [];

        foreach ($features as $feature) {
            $place = is_array($feature) ? self::place($feature) : null;

            if (null === $place) {
                continue;
            }

            // Derselbe Gegenstand in OpenStreetMap, oder für den Leser nicht zu unterscheiden.
            $properties = is_array($feature['properties'] ?? null) ? $feature['properties'] : [];
            $osmType = $properties['osm_type'] ?? null;
            $osmId = $properties['osm_id'] ?? null;
            $keys = [mb_strtolower($place->label . "\n" . $place->detail)];

            if (is_string($osmType) && is_int($osmId)) {
                $keys[] = $osmType . $osmId;
            }

            if ([] !== array_intersect_key(array_flip($keys), $seen)) {
                continue;
            }

            $seen += array_flip($keys);
            $places[] = $place;

            if (count($places) >= self::MAX_PLACES) {
                break;
            }
        }

        return $places;
    }

    /**
     * @param array<mixed> $feature
     */
    private static function place(array $feature): ?PlaceSuggestion
    {
        $geometry = $feature['geometry'] ?? null;
        $coordinates = is_array($geometry) && 'Point' === ($geometry['type'] ?? null) ? ($geometry['coordinates'] ?? null) : null;
        $longitude = is_array($coordinates) ? self::number($coordinates[0] ?? null) : null;
        $latitude = is_array($coordinates) ? self::number($coordinates[1] ?? null) : null;
        $properties = $feature['properties'] ?? null;

        if (null === $latitude || null === $longitude || !PlaceSuggestion::isPlace($latitude, $longitude) || !is_array($properties)) {
            return null;
        }

        $name = self::text($properties['name'] ?? null);
        $street = self::text($properties['street'] ?? null);
        $houseNumber = self::text($properties['housenumber'] ?? null);
        $address = null !== $street && null !== $houseNumber ? $street . ' ' . $houseNumber : $street;
        $label = $name ?? $address;

        if (null === $label) {
            return null;
        }

        $label = self::shorten($label, self::LABEL_MAX_LENGTH);
        $city = self::text($properties['city'] ?? null);
        $postcode = self::text($properties['postcode'] ?? null);

        // Die Postleitzahl steht nur vor ihrem Ort; ein Ort, der schon der Name ist, kommt
        // ohne sie nicht noch einmal.
        $candidates = [
            null !== $name ? $address : null,
            null !== $city && null !== $postcode ? $postcode . ' ' . $city : $city,
            self::text($properties['county'] ?? null) ?? self::text($properties['state'] ?? null),
            self::text($properties['country'] ?? null),
        ];

        $parts = [];
        $taken = [mb_strtolower($label) => true];

        foreach ($candidates as $candidate) {
            if (null === $candidate || isset($taken[mb_strtolower($candidate)])) {
                continue;
            }

            $taken[mb_strtolower($candidate)] = true;
            $parts[] = $candidate;
        }

        return new PlaceSuggestion(
            $label,
            self::shorten(implode(', ', $parts), self::DETAIL_MAX_LENGTH),
            round($latitude, 6),
            round($longitude, 6),
            self::bounds($properties['extent'] ?? null),
        );
    }

    /**
     * Photons `extent` ist `[West, Nord, Ost, Süd]`; zurück geht `[Süd, Nord, West, Ost]`.
     * Null, wenn es keine Fläche auf der Erde ist — auch über die Datumsgrenze hinweg, das
     * kann die Karte so nicht zeigen. Photon meldet solche Flächen (Fidschi, Russland, USA)
     * nicht mit West > Ost, sondern als ganze Erdbreite von -180 bis 180; deshalb fällt auch
     * alles weg, was breiter als eine halbe Erde ist. Die Karte springt dann auf den Punkt.
     *
     * @return array{float, float, float, float}|null
     */
    private static function bounds(mixed $extent): ?array
    {
        if (!is_array($extent) || !array_is_list($extent) || 4 !== count($extent)) {
            return null;
        }

        [$west, $north, $east, $south] = array_map(self::number(...), $extent);

        if (null === $west || null === $north || null === $east || null === $south
            || abs($west) > 180.0 || abs($east) > 180.0 || abs($north) > 90.0 || abs($south) > 90.0
            || $west > $east || $south > $north || $east - $west > self::MAX_BOUNDS_WIDTH) {
            return null;
        }

        return [round($south, 6), round($north, 6), round($west, 6), round($east, 6)];
    }

    private static function number(mixed $value): ?float
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value) ? (float) $value : null;
    }

    /**
     * Ein Textfeld des Dienstes als eine Zeile reiner Text; null, wenn nichts übrig bleibt.
     * Steuer- und Formatzeichen (auch Richtungswechsel) fallen weg.
     */
    private static function text(mixed $value): ?string
    {
        if (!is_string($value) || strlen($value) > 1000 || !mb_check_encoding($value, 'UTF-8')) {
            return null;
        }

        $value = (string) preg_replace('/[\p{Cc}\p{Cf}\p{Co}\p{Cn}]+/u', ' ', $value);
        $value = trim((string) preg_replace('/\s+/u', ' ', $value));

        return '' === $value ? null : $value;
    }

    private static function shorten(string $text, int $length): string
    {
        return mb_strlen($text) > $length ? rtrim(mb_substr($text, 0, $length - 1)) . '…' : $text;
    }

    /**
     * @return list<PlaceSuggestion>|null
     */
    private static function remembered(mixed $rows): ?array
    {
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > self::MAX_PLACES) {
            return null;
        }

        $places = array_map(PlaceSuggestion::fromArray(...), $rows);

        return in_array(null, $places, true) ? null : $places;
    }
}
