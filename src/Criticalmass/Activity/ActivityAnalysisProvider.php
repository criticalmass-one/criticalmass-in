<?php declare(strict_types=1);

namespace App\Criticalmass\Activity;

use App\Criticalmass\Activity\Sensor\SensorAnalyzer;
use App\Criticalmass\Activity\Sensor\SensorRecordingCodec;
use App\Criticalmass\TrackAnalysis\TrackAnalysis;
use App\Criticalmass\TrackAnalysis\TrackAnalyzer;
use App\Entity\Activity;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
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
        private readonly SensorRecordingCodec $sensorCodec,
        private readonly SensorAnalyzer $sensorAnalyzer,
        #[Autowire(service: 'cache.activity_analysis')]
        private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function analyze(Activity $activity): ?TrackAnalysis
    {
        $key = self::key((int) $activity->getId(), $activity->getFileHash());

        return $this->cache->get($key, function (ItemInterface $item) use ($activity): ?TrackAnalysis {
            $item->expiresAfter(60 * 60 * 24 * 30);

            try {
                $content = $this->storage->read($activity->getFilename());

                if (str_ends_with($activity->getFilename(), ActivityFileStorage::SENSOR_SUFFIX)) {
                    return $this->sensorAnalyzer->analyze($this->sensorCodec->decode($content));
                }

                $gpxFile = $this->pointReader->parse($content);

                return $this->analyzer->analyze($this->pointReader->points($gpxFile));
            } catch (\Throwable $exception) {
                $this->logger->warning('Aktivität {id} konnte nicht ausgewertet werden: {message}', ['id' => $activity->getId(), 'message' => $exception->getMessage()]);
                $item->expiresAfter(600);

                return null;
            }
        });
    }

    public function forget(int $activityId, string $fileHash): void
    {
        $this->cache->delete(self::key($activityId, $fileHash));
    }

    private static function key(int $activityId, string $fileHash): string
    {
        return sprintf('activity_analysis_%d_%d_%s', self::VERSION, $activityId, $fileHash);
    }
}
