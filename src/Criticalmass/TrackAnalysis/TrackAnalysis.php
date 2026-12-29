<?php declare(strict_types=1);

namespace App\Criticalmass\TrackAnalysis;

/**
 * Ergebnis von TrackAnalyzer. Sensorwerte sind null, wenn der Track sie nicht enthält.
 */
final readonly class TrackAnalysis
{
    /**
     * @param array{average: float, max: float}|null              $heartRate
     * @param array{average: float, max: float}|null              $cadence
     * @param array{average: float, max: float}|null              $power
     * @param array{average: float, max: float, min?: float}|null $temperature
     * @param list<array{kilometers: int, seconds: int, speedKmh: float}> $bestEfforts
     * @param array<string, list<float|null>>                     $series
     */
    public function __construct(
        public float $distanceKm,
        public int $elapsedSeconds,
        public int $movingSeconds,
        public ?float $averageSpeedKmh,
        public ?float $maxSpeedKmh,
        public ?float $elevationGain,
        public ?array $heartRate,
        public ?array $cadence,
        public ?array $power,
        public ?array $temperature,
        public array $bestEfforts,
        public array $series,
    ) {
    }

    public function hasSensorData(): bool
    {
        return null !== $this->heartRate || null !== $this->cadence || null !== $this->power || null !== $this->temperature;
    }
}
