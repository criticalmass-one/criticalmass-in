<?php declare(strict_types=1);

namespace Tests\Criticalmass\Activity\Power;

use App\Criticalmass\Activity\Power\PowerCurveCalculator;
use App\Criticalmass\Geo\GpxService\TrackPointSensors;
use phpGPX\Models\Point;
use PHPUnit\Framework\TestCase;

class PowerCurveCalculatorTest extends TestCase
{
    public function testAnEffortInsideASteadyRide(): void
    {
        // 20 Minuten mit 150 W, darin eine Minute mit 400 W.
        $watts = array_fill(0, 1201, 150);

        for ($second = 600; $second < 660; ++$second) {
            $watts[$second] = 400;
        }

        $curve = $this->calculate($watts);

        self::assertNotNull($curve);
        self::assertSame([1, 5, 10, 30, 60, 120, 300, 600, 1200], array_keys($curve));
        self::assertSame(400, $curve[1]);
        self::assertSame(400, $curve[60]);
        self::assertSame(275, $curve[120]);
        self::assertSame(200, $curve[300]);
        self::assertSame((int) round((60 * 400 + 1140 * 150) / 1200), $curve[1200]);
    }

    public function testMatchesTheSlowCalculationOnIrregularData(): void
    {
        mt_srand(7);
        $watts = [];
        $perSecond = [];

        for ($second = 0; $second < 1500;) {
            $value = mt_rand(0, 600);
            $watts[$second] = $value;
            $gap = 0 === mt_rand(0, 20) ? mt_rand(11, 60) : mt_rand(1, 6);

            for ($i = 0; $i < $gap; ++$i) {
                $perSecond[$second + $i] = $i < 10 ? $value : 0;
            }

            $second += $gap;
        }

        // Der letzte Messwert hat keine Dauer mehr.
        $perSecond = array_slice($perSecond, 0, (int) array_key_last($watts));
        $curve = $this->calculate($watts);
        self::assertNotNull($curve);

        foreach ($curve as $duration => $value) {
            $best = 0;

            for ($start = 0; $start + $duration <= count($perSecond); ++$start) {
                $best = max($best, array_sum(array_slice($perSecond, $start, $duration)));
            }

            self::assertSame((int) round($best / $duration), $value, sprintf('%d s', $duration));
        }
    }

    public function testAPauseCountsAsZero(): void
    {
        $watts = array_fill(0, 61, 300);
        // Nach einer Stunde Pause geht es weiter.
        $watts += array_fill(3660, 61, 300);

        $curve = $this->calculate($watts);

        self::assertNotNull($curve);
        self::assertSame(300, $curve[60]);
        self::assertLessThan(20, $curve[3600]);
    }

    public function testSensorSpikesAreIgnored(): void
    {
        $watts = array_fill(0, 61, 200);
        $watts[30] = 65535;

        $curve = $this->calculate($watts);

        self::assertNotNull($curve);
        self::assertSame(200, $curve[1]);
    }

    public function testWithoutPowerThereIsNoCurve(): void
    {
        self::assertNull($this->calculate(array_fill(0, 61, null)));
        self::assertNull($this->calculate(array_fill(0, 61, 0)));
        self::assertNull($this->calculate([0 => 250]));
        self::assertNull($this->calculate([]));
    }

    /**
     * @param array<int, int|null> $watts je Sekunde
     *
     * @return array<int, int>|null
     */
    private function calculate(array $watts): ?array
    {
        $points = [];

        foreach ($watts as $second => $value) {
            $point = new Point(Point::TRACKPOINT);
            $point->time = new \DateTime('@' . (1_700_000_000 + $second));
            TrackPointSensors::apply($point, power: null !== $value ? (float) $value : null);
            $points[] = $point;
        }

        return (new PowerCurveCalculator())->calculate($points);
    }
}
