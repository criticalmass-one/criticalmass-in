<?php declare(strict_types=1);

namespace App\Criticalmass\CriticalMaps;

use App\Entity\City;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Liest die von Critical Maps erkannten Gruppen einer Stadt
 * (`GET /api/city/{slug}/traces`). Ist Critical Maps nicht erreichbar, gibt es
 * eine leere Liste — keine Seite darf daran scheitern.
 */
class CriticalMapsTraceClient
{
    private const int CACHE_TTL = 6 * 3600;
    private const int TIMEOUT = 5;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger,
        private readonly string $criticalMapsUrl,
    ) {
    }

    /**
     * Alle geprüften Touren der Stadt zwischen zwei Tagen (beide einschließlich, als UTC-Tage gelesen),
     * nach Startzeit sortiert, indiziert nach criticalmass.in-Tour-ID.
     *
     * @return array<int, RideTraceSummary>
     */
    public function cityTraces(City $city, \DateTimeInterface $from, \DateTimeInterface $until): array
    {
        $slug = $city->getMainSlugString();

        if ('' === $slug) {
            return [];
        }

        $utc = new \DateTimeZone('UTC');
        // Der Kalendertag zählt so, wie er übergeben wird — keine Umrechnung, sonst rutscht 00:00 Berliner Zeit auf den Vortag.
        $fromDay = new \DateTimeImmutable($from->format('Y-m-d'), $utc);
        $untilDay = new \DateTimeImmutable($until->format('Y-m-d'), $utc);

        $traces = [];

        // Critical Maps nimmt höchstens zwei Jahre je Anfrage; in Jahresstücken bleibt jedes Stück gut cachebar.
        $chunkStart = $fromDay;

        while ($chunkStart <= $untilDay) {
            $chunkEnd = min($chunkStart->modify('+1 year -1 day'), $untilDay);

            foreach ($this->fetch($slug, $chunkStart, $chunkEnd) as $trace) {
                $traces[$trace->rideId] = $trace;
            }

            $chunkStart = $chunkEnd->modify('+1 day');
        }

        return $traces;
    }

    /**
     * @return list<RideTraceSummary>
     */
    private function fetch(string $slug, \DateTimeImmutable $from, \DateTimeImmutable $until): array
    {
        $key = sprintf('criticalmaps_traces_%s_%s_%s', md5($slug), $from->format('Ymd'), $until->format('Ymd'));

        try {
            return $this->cache->get($key, function (ItemInterface $item) use ($slug, $from, $until): array {
                $item->expiresAfter(self::CACHE_TTL);

                $data = $this->httpClient->request('GET', sprintf('%s/api/city/%s/traces', rtrim($this->criticalMapsUrl, '/'), rawurlencode($slug)), [
                    'query' => ['from' => $from->format('Y-m-d'), 'until' => $until->format('Y-m-d')],
                    'timeout' => self::TIMEOUT,
                ])->toArray();

                return array_values(array_map(
                    static fn (array $ride): RideTraceSummary => RideTraceSummary::fromArray($ride),
                    array_filter($data['rides'] ?? [], 'is_array'),
                ));
            });
        } catch (ExceptionInterface|\JsonException|\TypeError $exception) {
            // Fehlschläge nicht cachen: Das Callback wirft, der Cache bleibt leer.
            $this->logger->warning('Critical Maps traces unavailable', ['city' => $slug, 'exception' => $exception->getMessage()]);

            return [];
        }
    }
}
