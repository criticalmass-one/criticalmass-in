<?php declare(strict_types=1);

namespace App\Criticalmass\Activity\Power;

use App\Criticalmass\Geo\GpxService\TrackPointSensors;
use phpGPX\Models\Point;

/**
 * Leistungskurve einer Aufzeichnung: die höchste Durchschnittsleistung über feste Dauern.
 *
 * Ein Messwert gilt bis zum nächsten Punkt, höchstens aber MAX_HOLD_SECONDS — danach zählen
 * 0 Watt. Eine Pause zählt also mit 0 und verlängert keinen Antritt.
 */
class PowerCurveCalculator
{
    /** @var list<int> Sekunden */
    public const array DURATIONS = [1, 5, 10, 30, 60, 120, 300, 600, 1200, 1800, 3600, 7200, 10800, 18000];

    /** Manche Geräte schreiben nur bei Änderungen einen Punkt, mit einigen Sekunden Abstand. */
    private const int MAX_HOLD_SECONDS = 10;

    /** Darüber sind es Aussetzer des Sensors, keine Leistung. */
    private const float MAX_PLAUSIBLE_WATTS = 2500.0;

    /**
     * @param list<Point> $points der Zeit nach sortiert
     *
     * @return array<int, int>|null Watt je Dauer in Sekunden; null ohne Leistungsmesser
     */
    public function calculate(array $points): ?array
    {
        $samples = $this->samples($points);

        if (null === $samples) {
            return null;
        }

        [$times, $energy] = $this->energy($samples);
        $total = $times[count($times) - 1] - $times[0];
        $curve = [];

        foreach (self::DURATIONS as $duration) {
            if ($duration > $total) {
                break;
            }

            $curve[$duration] = (int) round($this->bestEnergy($times, $energy, $duration) / $duration);
        }

        // Nur Nullen: Der Sensor war gekoppelt, hat aber nie gemessen.
        return [] !== $curve && max($curve) > 0 ? $curve : null;
    }

    /**
     * @param list<Point> $points
     *
     * @return array<int, float>|null Watt je Zeitstempel
     */
    private function samples(array $points): ?array
    {
        $samples = [];
        $hasPower = false;

        foreach ($points as $point) {
            if (!$point->time instanceof \DateTimeInterface) {
                continue;
            }

            $watts = TrackPointSensors::power($point);
            $hasPower = $hasPower || null !== $watts;
            $samples[$point->time->getTimestamp()] = null !== $watts && $watts > 0 && $watts <= self::MAX_PLAUSIBLE_WATTS ? $watts : 0.0;
        }

        return $hasPower ? $samples : null;
    }

    /**
     * Geleistete Arbeit (Joule) bis zu jedem Zeitpunkt, an dem sich die Leistung ändert.
     * Dazwischen steigt sie gleichmäßig — so braucht auch eine lange Lücke nur einen Eintrag.
     *
     * @param non-empty-array<int, float> $samples
     *
     * @return array{non-empty-list<int>, non-empty-list<float>}
     */
    private function energy(array $samples): array
    {
        $times = [];
        $energy = [];
        $sum = 0.0;
        $previousTime = null;
        $previousWatts = 0.0;

        foreach ($samples as $time => $watts) {
            if (null !== $previousTime) {
                $held = min($time - $previousTime, self::MAX_HOLD_SECONDS);
                $sum += $previousWatts * $held;

                if ($previousTime + $held < $time) {
                    $times[] = $previousTime + $held;
                    $energy[] = $sum;
                }
            }

            $times[] = $time;
            $energy[] = $sum;
            $previousTime = $time;
            $previousWatts = $watts;
        }

        return [$times, $energy];
    }

    /**
     * Die Leistung ist stückweise konstant; das beste Fenster beginnt oder endet deshalb
     * immer an einem der Zeitpunkte. Beide Fälle in je einem Durchlauf.
     *
     * @param non-empty-list<int>   $times
     * @param non-empty-list<float> $energy
     */
    private function bestEnergy(array $times, array $energy, int $duration): float
    {
        $count = count($times);
        $first = $times[0];
        $last = $times[$count - 1];
        $best = 0.0;
        $startIndex = 0;
        $endIndex = 0;

        for ($i = 0; $i < $count; ++$i) {
            if ($times[$i] + $duration <= $last) {
                $best = max($best, $this->energyAt($times, $energy, $times[$i] + $duration, $endIndex) - $energy[$i]);
            }

            if ($times[$i] - $duration >= $first) {
                $best = max($best, $energy[$i] - $this->energyAt($times, $energy, $times[$i] - $duration, $startIndex));
            }
        }

        return $best;
    }

    /**
     * @param non-empty-list<int>   $times
     * @param non-empty-list<float> $energy
     * @param int                   $index  läuft über die Aufrufe mit; $time darf nur wachsen
     */
    private function energyAt(array $times, array $energy, int $time, int &$index): float
    {
        while (isset($times[$index + 1]) && $times[$index + 1] <= $time) {
            ++$index;
        }

        if ($times[$index] === $time || !isset($times[$index + 1])) {
            return $energy[$index];
        }

        $share = ($time - $times[$index]) / ($times[$index + 1] - $times[$index]);

        return $energy[$index] + $share * ($energy[$index + 1] - $energy[$index]);
    }
}
