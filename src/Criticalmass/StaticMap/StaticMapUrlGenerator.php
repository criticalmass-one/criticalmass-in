<?php declare(strict_types=1);

namespace App\Criticalmass\StaticMap;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Liefert die Adresse eines fertigen Kartenbilds von maps.jetzt.
 *
 * Fuer Vorschauen, die keine bedienbare Karte brauchen (Timeline): ein
 * Bild statt MapLibre und Leaflet je Eintrag. maps.jetzt erzeugt jedes Bild
 * einmal und legt es unter einem Hash ab; die Adresse merken wir uns hier,
 * damit eine Seite maps.jetzt nicht bei jedem Aufbau fragt.
 *
 * Faellt maps.jetzt aus, gibt es null und die Seite zeigt keine Karte. Das
 * merken wir uns kurz, damit eine Seite nicht bei jedem Eintrag erneut auf
 * das Timeout wartet.
 */
class StaticMapUrlGenerator
{
    public const int WIDTH = 800;
    public const int HEIGHT = 200;

    private const float TIMEOUT_SECONDS = 4.0;
    private const int URL_LIFETIME = 30 * 86400;
    private const int FAILURE_LIFETIME = 600;
    private const int MAX_CONSECUTIVE_FAILURES = 3;

    /**
     * So lange bestellt niemand ein entferntes Bild neu. Muss laenger sein als
     * CachedTimeline::TTL: Bis dahin zeigt die Timeline noch die alte Strecke.
     */
    private const int REMOVED_LIFETIME = 900;

    public const string RIDE_COLOR = '#a23336';
    public const string CITY_COLOR = '#2e7bb4';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        #[Autowire(service: 'cache.static_map')]
        private readonly CacheInterface&CacheItemPoolInterface $cache,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(MAPS_JETZT_URL)%')]
        private readonly string $mapsJetztUrl,
        #[Autowire('%env(MAPS_JETZT_TOKEN)%')]
        private readonly string $mapsJetztToken,
        private readonly StaticMapImageRegistry $registry,
    ) {
    }

    public function forPolyline(?string $polyline, ?string $color = null): ?string
    {
        if (null === $polyline || '' === $polyline) {
            return null;
        }

        return $this->generate($this->polylineElements($polyline, $color), self::routeHash($polyline));
    }

    /**
     * Zieht alle Bilder einer Strecke zurueck, in jeder Farbe, in der sie bestellt wurden, und
     * sperrt sie hier fuer kurze Zeit: forPolyline() liefert dann null. Fragt noch niemanden,
     * das Entfernen uebernimmt removeWithdrawn().
     */
    public function withdrawPolyline(string $polyline, ?string $color = null): void
    {
        if ('' === $this->mapsJetztToken || '' === $polyline) {
            return;
        }

        $payload = $this->payload($this->polylineElements($polyline, $color));
        $keys = $this->registry->withdraw($this->cacheKey($payload), self::routeHash($polyline), (string) json_encode($payload));

        foreach ($keys as $key) {
            $this->block($key);
        }
    }

    /**
     * Entfernt zurueckgezogene Bilder bei maps.jetzt. Was nicht gelingt, bleibt fuer den
     * naechsten Aufruf vorgemerkt.
     *
     * @param float $deadline Unix-Zeit, ab der kein weiteres Bild angefangen wird
     *
     * @return int Zahl der entfernten Bilder
     */
    public function removeWithdrawn(float $deadline = INF, int $limit = 200): int
    {
        if ('' === $this->mapsJetztToken) {
            return 0;
        }

        $removed = 0;
        $failures = 0;

        foreach ($this->registry->findWithdrawn($limit) as $image) {
            // Mehrere Fehlschlaege hintereinander: Der Dienst ist nicht da, der Rest wartet.
            if (microtime(true) >= $deadline || $failures >= self::MAX_CONSECUTIVE_FAILURES) {
                break;
            }

            if ($this->remove($image)) {
                $this->registry->forget($image['cache_key']);
                ++$removed;
                $failures = 0;
            } else {
                $this->registry->countAttempt($image['cache_key']);
                ++$failures;
            }
        }

        return $removed;
    }

    /**
     * Ist die Adresse nicht vermerkt, nennt sie der Dienst erneut: Gleicher Inhalt ergibt
     * dort dieselbe Datei.
     *
     * @param array{cache_key: string, route_hash: string, filename: ?string, payload: ?string} $image
     */
    private function remove(array $image): bool
    {
        $filename = $image['filename'];

        if (null === $filename) {
            $cached = $this->cache->getItem($image['cache_key'])->get();
            $payload = json_decode((string) $image['payload'], true);
            $url = \is_string($cached) ? $cached : (\is_array($payload) ? $this->requestUrl($payload) : null);

            if (null === $url) {
                $this->logger->warning('Kartenbild nicht entfernt: Adresse unbekannt');

                return false;
            }

            $filename = self::filename($url);
            $this->registry->remember($image['cache_key'], $image['route_hash'], $filename);
        }

        // Erst sperren, dann loeschen, sonst bestellt eine Ansicht dazwischen es neu. Auch beim
        // spaeteren Versuch: Zeigt ein anderer Track dieselbe Strecke, steht die Adresse
        // vielleicht wieder im Zwischenspeicher.
        $this->block($image['cache_key']);

        try {
            $statusCode = $this->httpClient->request('DELETE', rtrim($this->mapsJetztUrl, '/') . '/api/maps/' . rawurlencode($filename), [
                'auth_bearer' => $this->mapsJetztToken,
                'timeout' => self::TIMEOUT_SECONDS,
                'max_duration' => self::TIMEOUT_SECONDS,
            ])->getStatusCode();
        } catch (\Throwable $exception) {
            $this->logger->warning('Kartenbild nicht entfernt: ' . $exception->getMessage());

            return false;
        }

        // 404: Das Bild ist schon weg.
        if (300 <= $statusCode && 404 !== $statusCode) {
            $this->logger->warning('Kartenbild nicht entfernt', ['status' => $statusCode]);

            return false;
        }

        return true;
    }

    /**
     * Hebt withdrawPolyline() auf, wenn die Strecke wieder zu sehen ist.
     */
    public function allowPolyline(string $polyline, ?string $color = null): void
    {
        if ('' === $this->mapsJetztToken || '' === $polyline) {
            return;
        }

        $keys = $this->registry->restore(self::routeHash($polyline));

        foreach (array_unique([$this->cacheKey($this->payload($this->polylineElements($polyline, $color))), ...$keys]) as $key) {
            $this->cache->delete($key);
        }
    }

    private function block(string $cacheKey): void
    {
        $this->cache->save($this->cache->getItem($cacheKey)->set(null)->expiresAfter(self::REMOVED_LIFETIME));
    }

    private static function routeHash(string $polyline): string
    {
        return md5($polyline);
    }

    private static function filename(string $url): string
    {
        return basename((string) parse_url($url, \PHP_URL_PATH));
    }

    public function forMarker(?float $latitude, ?float $longitude, string $icon = 'bicycle', string $color = self::RIDE_COLOR): ?string
    {
        if (!$latitude || !$longitude) {
            return null;
        }

        return $this->generate([[
            'type' => 'marker',
            'lat' => round($latitude, 6),
            'lon' => round($longitude, 6),
            'icon' => $icon,
            'color' => $color,
        ]]);
    }

    /**
     * @param list<array<string, string|int|float>> $elements
     */
    private function generate(array $elements, ?string $routeHash = null): ?string
    {
        if ('' === $this->mapsJetztToken) {
            return null;
        }

        $payload = $this->payload($elements);
        $key = $this->cacheKey($payload);

        return $this->cache->get($key, function (ItemInterface $item) use ($payload, $key, $routeHash): ?string {
            $url = $this->requestUrl($payload);

            if (null !== $url && null !== $routeHash) {
                try {
                    $this->registry->remember($key, $routeHash, self::filename($url));
                } catch (\Throwable $exception) {
                    // Die Karte ist da; ohne Vermerk erfragt removeWithdrawn() die Adresse neu.
                    $this->logger->warning('Kartenbild nicht vermerkt', ['exception' => $exception::class]);
                }
            }

            $item->expiresAfter(null === $url ? self::FAILURE_LIFETIME : self::URL_LIFETIME);

            return $url;
        });
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function requestUrl(array $payload): ?string
    {
        try {
            $response = $this->httpClient->request('POST', rtrim($this->mapsJetztUrl, '/') . '/api/static-map', [
                'json' => $payload,
                'auth_bearer' => $this->mapsJetztToken,
                'timeout' => self::TIMEOUT_SECONDS,
                'max_duration' => self::TIMEOUT_SECONDS,
            ]);

            $url = $response->toArray()['url'] ?? null;

            if (is_string($url) && str_starts_with($url, 'https://')) {
                return $url;
            }

            $this->logger->warning('maps.jetzt lieferte keine Bildadresse', ['response' => $response->getContent(false)]);
        } catch (\Throwable $exception) {
            $this->logger->warning('maps.jetzt nicht erreichbar: ' . $exception->getMessage());
        }

        return null;
    }

    /**
     * @return list<array<string, string|int>>
     */
    private function polylineElements(string $polyline, ?string $color): array
    {
        return [[
            'type' => 'polyline',
            'data' => $polyline,
            'color' => $this->normalizeColor($color) ?? self::RIDE_COLOR,
            'strokeWidth' => 4,
        ]];
    }

    /**
     * @param list<array<string, string|int|float>> $elements
     *
     * @return array<string, mixed>
     */
    private function payload(array $elements): array
    {
        return [
            'width' => self::WIDTH,
            'height' => self::HEIGHT,
            'format' => 'webp',
            'elements' => $elements,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function cacheKey(array $payload): string
    {
        return 'static_map_' . md5((string) json_encode($payload));
    }

    private function normalizeColor(?string $color): ?string
    {
        return null !== $color && preg_match('/^#[0-9a-fA-F]{6}$/', $color) ? $color : null;
    }
}
