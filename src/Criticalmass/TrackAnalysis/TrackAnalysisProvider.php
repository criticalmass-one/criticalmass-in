<?php declare(strict_types=1);

namespace App\Criticalmass\TrackAnalysis;

use App\Criticalmass\Geo\GpxService\GpxServiceInterface;
use App\Entity\Track;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Liefert die Auswertung eines Tracks. Eine große GPX-Datei zu lesen dauert, deshalb
 * wird das Ergebnis je Track gemerkt; Zuschneiden oder ein neuer Upload ändern den
 * Schlüssel.
 */
class TrackAnalysisProvider
{
    private const int VERSION = 1;

    public function __construct(
        private readonly GpxServiceInterface $gpxService,
        private readonly TrackAnalyzer $analyzer,
        #[Autowire(service: 'cache.track_analysis')]
        private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function analyze(Track $track): ?TrackAnalysis
    {
        if (null === $track->getId() || null === $track->getTrackFilename()) {
            return null;
        }

        // Die Getter sind int, die Spalten aber nullable — ein frisch angelegter Track hat noch keinen Bereich.
        try {
            $range = [$track->getStartPoint(), $track->getEndPoint()];
        } catch (\TypeError) {
            $range = null;
        }

        $key = self::key($track->getId(), $track->getUpdatedAt(), $range[0] ?? null, $range[1] ?? null);

        return $this->cache->get($key, function (ItemInterface $item) use ($track, $range): ?TrackAnalysis {
            $item->expiresAfter(60 * 60 * 24 * 30);

            try {
                $points = null !== $range && $range[1] > $range[0] ? $this->gpxService->getPointsInRange($track) : $this->gpxService->getPoints($track);
            } catch (\Throwable $exception) {
                $this->logger->warning('Track {id} konnte nicht ausgewertet werden: {message}', ['id' => $track->getId(), 'message' => $exception->getMessage()]);

                return null;
            }

            return $this->analyzer->analyze($points);
        });
    }

    /**
     * Wirft die gemerkte Auswertung (Tempo, Puls, Leistung) und den Punktindex weg, bevor
     * die Datei des Tracks geloescht wird. Die Angaben stehen so in der Zeile des Tracks.
     */
    public function forget(int $trackId, ?\DateTimeInterface $updatedAt, ?int $startPoint, ?int $endPoint, ?string $trackFilename): void
    {
        $this->gpxService->forgetPointIndex($trackId, $trackFilename);
        $this->cache->delete(self::key($trackId, $updatedAt, $startPoint, $endPoint));
    }

    private static function key(int $trackId, ?\DateTimeInterface $updatedAt, ?int $startPoint, ?int $endPoint): string
    {
        return sprintf('track_analysis_%d_%d_%d_%d_%d', self::VERSION, $trackId, $updatedAt?->getTimestamp() ?? 0, $startPoint ?? 0, $endPoint ?? 0);
    }
}
