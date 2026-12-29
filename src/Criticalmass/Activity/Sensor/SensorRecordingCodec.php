<?php declare(strict_types=1);

namespace App\Criticalmass\Activity\Sensor;

use App\Criticalmass\Geo\GpxService\TrackPointSensors;
use phpGPX\Models\Point;

/**
 * Schreibt Messpunkte ohne Lage als JSON und liest sie zurück. GPX taugt dafür nicht: Es
 * verlangt je Punkt eine Koordinate, und ein Platzhalter 0/0 läge im Golf von Guinea.
 */
class SensorRecordingCodec
{
    /** Reihenfolge der Werte je Zeile, hinter dem Zeitstempel. */
    private const array FIELDS = ['heartRate', 'cadence', 'temperature', 'speed', 'power'];

    /**
     * @param list<Point> $points
     */
    public function encode(array $points): string
    {
        $rows = [];

        foreach ($points as $point) {
            if (!$point->time instanceof \DateTimeInterface) {
                continue;
            }

            $sensors = TrackPointSensors::values($point);
            $rows[] = [$point->time->getTimestamp(), ...array_map(static fn (string $field): ?float => $sensors[$field], self::FIELDS)];
        }

        return json_encode(['fields' => ['time', ...self::FIELDS], 'points' => $rows], JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<Point>
     */
    public function decode(string $json): array
    {
        $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        $points = [];

        foreach ($data['points'] as $row) {
            $values = array_combine($data['fields'], $row);
            $point = new Point(Point::TRACKPOINT);
            $point->time = new \DateTime('@' . $values['time']);
            TrackPointSensors::apply(
                $point,
                heartRate: $values['heartRate'],
                cadence: $values['cadence'],
                temperature: $values['temperature'],
                speedMetersPerSecond: $values['speed'],
                power: $values['power'],
            );
            $points[] = $point;
        }

        return $points;
    }
}
