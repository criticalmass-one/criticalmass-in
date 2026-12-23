<?php declare(strict_types=1);

namespace App\Criticalmass\Activity;

use App\Criticalmass\TrackAnalysis\TrackAnalysis;
use App\Criticalmass\TrackAnalysis\TrackAnalyzer;
use App\Entity\Activity;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Kurven und Bestzeiten einer Aktivität, aus der abgelegten Datei gerechnet und gemerkt.
 * Die Kennzahlen selbst stehen schon in der Zeile; das hier braucht nur die Einzelansicht.
 */
class ActivityAnalysisProvider
{
    private const int VERSION = 1;

    public function __construct(
        private readonly ActivityFileStorage $storage,
        private readonly GpxPointReader $pointReader,
        private readonly TrackAnalyzer $analyzer,
        private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function analyze(Activity $activity): ?TrackAnalysis
    {
        $key = sprintf('activity_analysis_%d_%d_%s', self::VERSION, $activity->getId(), $activity->getFileHash());

        return $this->cache->get($key, function (ItemInterface $item) use ($activity): ?TrackAnalysis {
            $item->expiresAfter(60 * 60 * 24 * 30);

            try {
                $gpxFile = $this->pointReader->parse($this->storage->read($activity->getFilename()));

                return $this->analyzer->analyze($this->pointReader->points($gpxFile));
            } catch (\Throwable $exception) {
                $this->logger->warning('Aktivität {id} konnte nicht ausgewertet werden: {message}', ['id' => $activity->getId(), 'message' => $exception->getMessage()]);
                $item->expiresAfter(600);

                return null;
            }
        });
    }
}
