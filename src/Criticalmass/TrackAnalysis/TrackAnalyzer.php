<?php declare(strict_types=1);

namespace App\Criticalmass\TrackAnalysis;

use App\Criticalmass\Geo\GpxService\TrackPointSensors;
use phpGPX\Helpers\SerializationHelper;
use phpGPX\Models\Point;

/**
 * Wertet die Punkte eines Tracks aus: Kennzahlen, Kurven entlang der Strecke und
 * Bestzeiten über feste Distanzen.
 *
 * Tempo wird aus Lage und Zeit berechnet, nicht aus einem mitgeschriebenen Tempowert —
 * so geht es für jeden Track, auch für Handy-Aufzeichnungen ohne Sensoren. Damit das
 * GPS-Zittern die Kurve nicht zerreißt, gilt je Punkt das Tempo über ein Zeitfenster.
 */
class TrackAnalyzer
{
    /** Abschnitte darüber sind GPS-Sprünge, keine Fahrt. */
    private const float MAX_PLAUSIBLE_KMH = 80.0;

    /** Darunter gilt die Zeit als Stehzeit. */
    private const float MOVING_KMH = 3.0;

    /** Längere Lücken zwischen zwei Punkten sind Pausen der Aufzeichnung. */
    private const int MAX_MOVING_GAP_SECONDS = 300;

    /** Halbe Breite des Zeitfensters, über das das Tempo je Punkt gemittelt wird. */
    private const int SPEED_WINDOW_SECONDS = 15;

    /** Höhenänderungen unter dieser Schwelle sind Rauschen. */
    private const float ELEVATION_THRESHOLD_METERS = 3.0;

    private const int SERIES_BUCKETS = 400;

    /** @var list<int> */
    private const array BEST_EFFORT_KILOMETERS = [1, 5, 10, 20, 50];

    /**
     * @param array<Point> $gpxPoints
     */
    public function analyze(array $gpxPoints): ?TrackAnalysis
    {
        $points = $this->readPoints($gpxPoints);

        if (count($points) < 2) {
            return null;
        }

        $count = count($points);
        $distance = [0.0];
        $movingSeconds = 0;

        for ($i = 1; $i < $count; ++$i) {
            $meters = $this->haversine($points[$i - 1], $points[$i]);
            $seconds = $points[$i]['time'] - $points[$i - 1]['time'];
            $kmh = $seconds > 0 ? $meters / $seconds * 3.6 : 0.0;

            if ($kmh > self::MAX_PLAUSIBLE_KMH || ($seconds <= 0 && $meters > 50)) {
                $meters = 0.0;
                $kmh = 0.0;
            }

            $distance[$i] = $distance[$i - 1] + $meters;

            if ($kmh >= self::MOVING_KMH && $seconds <= self::MAX_MOVING_GAP_SECONDS) {
                $movingSeconds += $seconds;
            }
        }

        $speeds = $this->smoothedSpeeds($points, $distance);
        $totalMeters = $distance[$count - 1];
        $elapsedSeconds = $points[$count - 1]['time'] - $points[0]['time'];

        return new TrackAnalysis(
            distanceKm: $totalMeters / 1000,
            elapsedSeconds: $elapsedSeconds,
            movingSeconds: $movingSeconds,
            averageSpeedKmh: $movingSeconds > 0 ? $totalMeters / $movingSeconds * 3.6 : null,
            maxSpeedKmh: [] !== $speeds ? max($speeds) : null,
            elevationGain: $this->elevationGain($points),
            heartRate: $this->summary($points, 'hr'),
            cadence: $this->summary($points, 'cad', ignoreZero: true),
            power: $this->summary($points, 'power'),
            temperature: $this->summary($points, 'temp', withMin: true),
            bestEfforts: $this->bestEfforts($points, $distance),
            series: $this->series($points, $distance, $speeds),
        );
    }

    /**
     * @param array<Point> $gpxPoints
     *
     * @return list<array{lat: float, lon: float, time: int, ele: ?float, hr: ?float, cad: ?float, temp: ?float, power: ?float}>
     */
    private function readPoints(array $gpxPoints): array
    {
        $points = [];
        $lastTime = null;

        foreach ($gpxPoints as $point) {
            if (null === $point->latitude || null === $point->longitude || !$point->time instanceof \DateTimeInterface) {
                continue;
            }

            $time = $point->time->getTimestamp();

            // Zeitsprünge zurück (zusammengeklebte Aufzeichnungen) würden Tempo und Dauer verfälschen.
            if (null !== $lastTime && $time < $lastTime) {
                continue;
            }

            $lastTime = $time;
            // Über die Serialisierung von phpGPX gelesen: Die Bibliothek dokumentiert die
            // Erweiterungen als nie leer, bei Punkten ohne Messwerte sind sie es aber.
            $extensions = SerializationHelper::serialize($point->extensions);
            $sensors = is_array($extensions) && is_array($extensions['trackpoint'] ?? null) ? $extensions['trackpoint'] : [];
            $unsupported = is_array($extensions) && is_array($extensions['unsupported'] ?? null) ? $extensions['unsupported'] : [];

            $points[] = [
                'lat' => (float) $point->latitude,
                'lon' => (float) $point->longitude,
                'time' => $time,
                'ele' => null !== $point->elevation ? (float) $point->elevation : null,
                'hr' => self::number($sensors['hr'] ?? null),
                'cad' => self::number($sensors['cad'] ?? null),
                'temp' => self::number($sensors['aTemp'] ?? null),
                'power' => self::number($unsupported[TrackPointSensors::POWER] ?? null),
            ];
        }

        return $points;
    }

    /**
     * @param list<array{lat: float, lon: float, time: int}> $points
     * @param list<float>                                    $distance
     *
     * @return list<float>
     */
    private function smoothedSpeeds(array $points, array $distance): array
    {
        $count = count($points);
        $speeds = [];
        $left = 0;
        $right = 0;

        for ($i = 0; $i < $count; ++$i) {
            $time = $points[$i]['time'];

            while ($points[$left]['time'] < $time - self::SPEED_WINDOW_SECONDS) {
                ++$left;
            }

            if ($right < $i) {
                $right = $i;
            }

            while ($right + 1 < $count && $points[$right + 1]['time'] <= $time + self::SPEED_WINDOW_SECONDS) {
                ++$right;
            }

            $seconds = $points[$right]['time'] - $points[$left]['time'];
            $kmh = $seconds > 0 ? ($distance[$right] - $distance[$left]) / $seconds * 3.6 : 0.0;

            $speeds[$i] = min($kmh, self::MAX_PLAUSIBLE_KMH);
        }

        return $speeds;
    }

    /**
     * @param list<array{ele: ?float}> $points
     */
    private function elevationGain(array $points): ?float
    {
        $reference = null;
        $gain = 0.0;

        foreach ($points as $point) {
            if (null === $point['ele']) {
                continue;
            }

            if (null === $reference) {
                $reference = $point['ele'];

                continue;
            }

            $difference = $point['ele'] - $reference;

            if ($difference >= self::ELEVATION_THRESHOLD_METERS) {
                $gain += $difference;
                $reference = $point['ele'];
            } elseif ($difference <= -self::ELEVATION_THRESHOLD_METERS) {
                $reference = $point['ele'];
            }
        }

        return null !== $reference ? $gain : null;
    }

    /**
     * @param list<array<string, float|int|null>> $points
     *
     * @return array{average: float, max: float, min?: float}|null
     */
    private function summary(array $points, string $field, bool $ignoreZero = false, bool $withMin = false): ?array
    {
        $values = [];

        foreach ($points as $point) {
            $value = $point[$field];

            if (null === $value || ($ignoreZero && $value <= 0)) {
                continue;
            }

            $values[] = (float) $value;
        }

        if ([] === $values) {
            return null;
        }

        $summary = ['average' => array_sum($values) / count($values), 'max' => max($values)];

        if ($withMin) {
            $summary['min'] = min($values);
        }

        return $summary;
    }

    /**
     * Schnellste Zeit je Distanz, über das ganze Stück gemessen, Stehzeiten eingeschlossen.
     *
     * @param list<array{time: int}> $points
     * @param list<float>            $distance
     *
     * @return list<array{kilometers: int, seconds: int, speedKmh: float}>
     */
    private function bestEfforts(array $points, array $distance): array
    {
        $count = count($points);
        $efforts = [];

        foreach (self::BEST_EFFORT_KILOMETERS as $kilometers) {
            $meters = $kilometers * 1000;

            if ($distance[$count - 1] < $meters) {
                break;
            }

            $best = null;
            $start = 0;

            for ($end = 1; $end < $count; ++$end) {
                while ($start + 1 < $end && $distance[$end] - $distance[$start + 1] >= $meters) {
                    ++$start;
                }

                if ($distance[$end] - $distance[$start] < $meters) {
                    continue;
                }

                $seconds = $points[$end]['time'] - $points[$start]['time'];

                if ($seconds > 0 && (null === $best || $seconds < $best)) {
                    $best = $seconds;
                }
            }

            if (null !== $best) {
                $efforts[] = ['kilometers' => $kilometers, 'seconds' => $best, 'speedKmh' => $meters / $best * 3.6];
            }
        }

        return $efforts;
    }

    /**
     * Mittelwerte je Abschnitt gleicher Länge, höchstens SERIES_BUCKETS Stück. Eine Reihe
     * ohne einen einzigen Wert entfällt.
     *
     * @param list<array<string, float|int|null>> $points
     * @param list<float>                         $distance
     * @param list<float>                         $speeds
     *
     * @return array<string, list<float|null>>
     */
    private function series(array $points, array $distance, array $speeds): array
    {
        $count = count($points);
        $total = $distance[$count - 1];

        if ($total <= 0) {
            return [];
        }

        $fields = ['ele' => 'elevation', 'hr' => 'heartRate', 'cad' => 'cadence', 'temp' => 'temperature', 'power' => 'power'];
        $buckets = min(self::SERIES_BUCKETS, $count);
        $sums = [];

        for ($i = 0; $i < $count; ++$i) {
            $bucket = min($buckets - 1, (int) floor($distance[$i] / $total * $buckets));

            $sums['speed'][$bucket][] = $speeds[$i];

            foreach ($fields as $field => $name) {
                if (null !== $points[$i][$field]) {
                    $sums[$name][$bucket][] = (float) $points[$i][$field];
                }
            }
        }

        $series = ['distance' => []];

        for ($bucket = 0; $bucket < $buckets; ++$bucket) {
            $series['distance'][] = round(($bucket + 0.5) / $buckets * $total / 1000, 3);
        }

        foreach (array_merge(['speed'], array_values($fields)) as $name) {
            if (!isset($sums[$name])) {
                continue;
            }

            $values = [];

            for ($bucket = 0; $bucket < $buckets; ++$bucket) {
                $bucketValues = $sums[$name][$bucket] ?? [];
                $values[] = [] !== $bucketValues ? round(array_sum($bucketValues) / count($bucketValues), 1) : null;
            }

            $series[$name] = $values;
        }

        return $series;
    }

    /**
     * @param array{lat: float, lon: float} $a
     * @param array{lat: float, lon: float} $b
     */
    private function haversine(array $a, array $b): float
    {
        $lat1 = deg2rad($a['lat']);
        $lat2 = deg2rad($b['lat']);
        $deltaLat = $lat2 - $lat1;
        $deltaLon = deg2rad($b['lon'] - $a['lon']);

        $h = sin($deltaLat / 2) ** 2 + cos($lat1) * cos($lat2) * sin($deltaLon / 2) ** 2;

        return 2 * 6371000 * asin(min(1.0, sqrt($h)));
    }

    private static function number(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }
}
