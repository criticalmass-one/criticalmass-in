<?php declare(strict_types=1);

namespace App\Criticalmass\Activity\Sensor;

use App\Criticalmass\Geo\GpxService\TrackPointSensors;
use App\Criticalmass\TrackAnalysis\TrackAnalysis;
use phpGPX\Models\Point;

/**
 * Wertet eine Aufzeichnung ohne Lage aus. Das Gegenstück zum TrackAnalyzer: Strecke und
 * Tempo kommen aus dem Tempowert des Geräts, die Kurven laufen über die Zeit.
 */
class SensorAnalyzer
{
    /** Längere Lücken zwischen zwei Punkten sind Pausen der Aufzeichnung. */
    private const int MAX_GAP_SECONDS = 60;

    private const int SERIES_BUCKETS = 400;

    /**
     * @param list<Point> $points der Zeit nach sortiert
     */
    public function analyze(array $points): ?TrackAnalysis
    {
        $samples = [];

        foreach ($points as $point) {
            if ($point->time instanceof \DateTimeInterface) {
                $samples[] = ['time' => $point->time->getTimestamp()] + TrackPointSensors::values($point);
            }
        }

        $count = count($samples);

        if ($count < 2) {
            return null;
        }

        $elapsed = $samples[$count - 1]['time'] - $samples[0]['time'];

        if ($elapsed <= 0) {
            return null;
        }

        $meters = 0.0;
        $recordedSeconds = 0;

        for ($i = 1; $i < $count; ++$i) {
            $seconds = $samples[$i]['time'] - $samples[$i - 1]['time'];

            if ($seconds > self::MAX_GAP_SECONDS) {
                continue;
            }

            $recordedSeconds += $seconds;
            $meters += ($samples[$i - 1]['speed'] ?? 0.0) * $seconds;
        }

        $speeds = array_filter(array_column($samples, 'speed'), static fn (?float $speed): bool => null !== $speed && $speed > 0);

        return new TrackAnalysis(
            distanceKm: $meters / 1000,
            elapsedSeconds: $elapsed,
            movingSeconds: $recordedSeconds,
            averageSpeedKmh: $meters > 0 && $recordedSeconds > 0 ? $meters / $recordedSeconds * 3.6 : null,
            maxSpeedKmh: [] !== $speeds ? max($speeds) * 3.6 : null,
            elevationGain: null,
            heartRate: $this->summary($samples, 'heartRate'),
            cadence: $this->summary($samples, 'cadence', ignoreZero: true),
            power: $this->summary($samples, 'power'),
            temperature: $this->temperature($samples),
            bestEfforts: [],
            series: $this->series($samples, $elapsed),
        );
    }

    /**
     * @param list<array{time: int, heartRate: ?float, cadence: ?float, temperature: ?float, speed: ?float, power: ?float}> $samples
     * @param 'heartRate'|'cadence'|'power'|'temperature'                                                                    $field
     *
     * @return array{average: float, max: float}|null
     */
    private function summary(array $samples, string $field, bool $ignoreZero = false): ?array
    {
        $values = array_filter(array_column($samples, $field), static fn (?float $value): bool => null !== $value && (!$ignoreZero || $value > 0));

        return [] !== $values ? ['average' => array_sum($values) / count($values), 'max' => max($values)] : null;
    }

    /**
     * @param list<array{time: int, heartRate: ?float, cadence: ?float, temperature: ?float, speed: ?float, power: ?float}> $samples
     *
     * @return array{average: float, max: float, min: float}|null
     */
    private function temperature(array $samples): ?array
    {
        $summary = $this->summary($samples, 'temperature');
        $values = array_filter(array_column($samples, 'temperature'), static fn (?float $value): bool => null !== $value);

        return null !== $summary && [] !== $values ? $summary + ['min' => min($values)] : null;
    }

    /**
     * Mittelwerte je gleich langem Zeitabschnitt; `time` in Sekunden seit Beginn. Eine Reihe
     * ohne einen einzigen Wert entfällt.
     *
     * @param non-empty-list<array{time: int, heartRate: ?float, cadence: ?float, temperature: ?float, speed: ?float, power: ?float}> $samples
     *
     * @return array<string, list<float|null>>
     */
    private function series(array $samples, int $elapsed): array
    {
        $buckets = min(self::SERIES_BUCKETS, count($samples));
        $start = $samples[0]['time'];
        $sums = [];

        foreach ($samples as $sample) {
            $bucket = min($buckets - 1, intdiv(($sample['time'] - $start) * $buckets, $elapsed));

            foreach (['speed', 'heartRate', 'cadence', 'temperature', 'power'] as $name) {
                if (null !== $sample[$name]) {
                    $sums[$name][$bucket][] = 'speed' === $name ? $sample[$name] * 3.6 : $sample[$name];
                }
            }
        }

        $series = ['time' => []];

        for ($bucket = 0; $bucket < $buckets; ++$bucket) {
            $series['time'][] = round(($bucket + 0.5) / $buckets * $elapsed, 1);
        }

        foreach ($sums as $name => $values) {
            $series[$name] = [];

            for ($bucket = 0; $bucket < $buckets; ++$bucket) {
                $series[$name][] = isset($values[$bucket]) ? round(array_sum($values[$bucket]) / count($values[$bucket]), 1) : null;
            }
        }

        return $series;
    }
}
