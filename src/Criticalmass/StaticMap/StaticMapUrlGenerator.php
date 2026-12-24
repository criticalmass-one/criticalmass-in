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
    ) {
    }

    public function forPolyline(?string $polyline, ?string $color = null): ?string
    {
        if (null === $polyline || '' === $polyline) {
            return null;
        }

        return $this->generate($this->polylineElements($polyline, $color));
    }

    /**
     * Entfernt das Bild einer Strecke bei maps.jetzt und sperrt sie hier fuer
     * kurze Zeit, forPolyline() liefert dann null.
     *
     * Ist die Adresse nicht mehr gemerkt, nennt sie der Dienst erneut: Gleicher
     * Inhalt ergibt dort dieselbe Datei.
     */
    public function removePolyline(string $polyline, ?string $color = null): bool
    {
        if ('' === $this->mapsJetztToken || '' === $polyline) {
            return false;
        }

        $payload = $this->payload($this->polylineElements($polyline, $color));
        $item = $this->cache->getItem($this->cacheKey($payload));
        $url = $item->get();

        // Erst sperren, dann loeschen, sonst bestellt eine Ansicht dazwischen es neu.
        $this->cache->save($item->set(null)->expiresAfter(self::REMOVED_LIFETIME));

        $url ??= $this->requestUrl($payload);

        if (null === $url) {
            $this->logger->warning('Kartenbild nicht entfernt: Adresse unbekannt');

            return false;
        }

        try {
            $filename = basename((string) parse_url($url, \PHP_URL_PATH));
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
     * Hebt die Sperre aus removePolyline() auf, wenn die Strecke wieder zu sehen ist.
     */
    public function allowPolyline(string $polyline, ?string $color = null): void
    {
        $this->cache->delete($this->cacheKey($this->payload($this->polylineElements($polyline, $color))));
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
    private function generate(array $elements): ?string
    {
        if ('' === $this->mapsJetztToken) {
            return null;
        }

        $payload = $this->payload($elements);
        $key = $this->cacheKey($payload);

        return $this->cache->get($key, function (ItemInterface $item) use ($payload): ?string {
            $url = $this->requestUrl($payload);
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
