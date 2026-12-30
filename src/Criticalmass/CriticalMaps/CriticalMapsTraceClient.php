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
 * eine leere Liste — keine Seite darf daran scheitern. Danach ruht der Abruf kurz
 * fuer alle Staedte; was im Cache liegt, wird weiter gezeigt.
 */
class CriticalMapsTraceClient
{
    private const int CACHE_TTL = 6 * 3600;
    private const int TIMEOUT = 5;
    private const float MAX_DURATION = 8.0;
    /** Sekunden, die eine abgelehnte Anfrage gemerkt wird. */
    private const int REFUSED_TTL = 600;
    /** Sekunden ohne neue Anfragen, nachdem der Dienst nicht geantwortet hat. */
    private const int PAUSE = 60;
    private const string PAUSE_KEY = 'criticalmaps_traces_pause';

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
            return $this->cache->get($key, function (ItemInterface $item, bool &$save) use ($slug, $from, $until): array {
                if ($this->isPaused()) {
                    $save = false;

                    return [];
                }

                $response = $this->httpClient->request('GET', sprintf('%s/api/city/%s/traces', rtrim($this->criticalMapsUrl, '/'), rawurlencode($slug)), [
                    'query' => ['from' => $from->format('Y-m-d'), 'until' => $until->format('Y-m-d')],
                    'timeout' => self::TIMEOUT,
                    'max_duration' => self::MAX_DURATION,
                ]);
                $status = $response->getStatusCode();

                // Betrifft nur diese Anfrage, etwa eine dort unbekannte Stadt; ueberlastet ist der Dienst nicht.
                if ($status >= 400 && $status < 500 && 429 !== $status) {
                    $item->expiresAfter(self::REFUSED_TTL);

                    return [];
                }

                $item->expiresAfter(self::CACHE_TTL);
                $rides = $response->toArray()['rides'] ?? [];

                return $this->summaries(is_array($rides) ? $rides : []);
            });
        } catch (ExceptionInterface $exception) {
            $this->pause();
            // Ohne Meldungstext, der die ganze Adresse der Anfrage enthaelt.
            $this->logger->warning('Critical Maps traces unavailable', ['city' => $slug, 'exception' => $exception::class]);

            return [];
        }
    }

    /**
     * Ein unlesbarer Eintrag faellt allein weg.
     *
     * @param array<mixed> $rides
     *
     * @return list<RideTraceSummary>
     */
    private function summaries(array $rides): array
    {
        $summaries = [];
        $skipped = 0;

        foreach ($rides as $ride) {
            try {
                $summaries[] = RideTraceSummary::fromArray(is_array($ride) ? $ride : []);
            } catch (\InvalidArgumentException|\DateMalformedStringException) {
                ++$skipped;
            }
        }

        if ($skipped > 0) {
            $this->logger->warning('Unreadable Critical Maps rides skipped', ['count' => $skipped]);
        }

        return $summaries;
    }

    private function isPaused(): bool
    {
        return $this->cache->get(self::PAUSE_KEY, static function (ItemInterface $item, bool &$save): bool {
            $save = false;

            return false;
        });
    }

    private function pause(): void
    {
        $this->cache->get(self::PAUSE_KEY, static function (ItemInterface $item): bool {
            $item->expiresAfter(self::PAUSE);

            return true;
        });
    }
}
