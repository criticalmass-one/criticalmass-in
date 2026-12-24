<?php declare(strict_types=1);

namespace Tests\Criticalmass\TrackAnalysis;

use App\Criticalmass\TrackAnalysis\ElevationGain;
use PHPUnit\Framework\TestCase;

class ElevationGainTest extends TestCase
{
    public function testStepsBelowTheThresholdAreNoise(): void
    {
        // 100 → 110 und 104 → 114; die Schritte unter drei Metern und der Abstieg zählen nicht.
        $this->assertSame(20.0, ElevationGain::sum([100.0, 101.0, 100.5, 110.0, null, 104.0, 114.0, 113.0]));
        $this->assertSame(3.0, ElevationGain::sum([10.0, 13.0]));
        $this->assertSame(0.0, ElevationGain::sum([10.0, 12.9, 10.0, 12.9]));
    }

    public function testWithoutAnyElevationThereIsNoGain(): void
    {
        $this->assertNull(ElevationGain::sum([]));
        $this->assertNull(ElevationGain::sum([null, null]));
        $this->assertSame(0.0, ElevationGain::sum([null, 12.0]));
    }
}
