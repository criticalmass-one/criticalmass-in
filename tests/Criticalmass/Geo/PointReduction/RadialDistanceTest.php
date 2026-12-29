<?php declare(strict_types=1);

namespace Tests\Criticalmass\Geo\PointReduction;

use App\Criticalmass\Geo\PointReduction\RadialDistance;
use App\Enum\PolylineResolution;
use PHPUnit\Framework\TestCase;
use PointReduction\Algorithms\RadialDistance as LibraryRadialDistance;

/**
 * Fund G4: Die Bibliothek ruft nach jedem behaltenen Punkt array_values() über die ganze
 * Liste. Fällt dabei jeweils ein Punkt weg, wird jedes Mal kopiert — quadratisch.
 */
class RadialDistanceTest extends TestCase
{
    public function testMatchesTheLibraryOnRandomTracks(): void
    {
        mt_srand(1621);

        foreach (PolylineResolution::cases() as $resolution) {
            for ($run = 0; $run < 20; ++$run) {
                $points = [];
                $latitude = 53.55;
                $longitude = 9.99;

                for ($i = 0; $i < 500; ++$i) {
                    $latitude += (mt_rand(-1000, 1000) / 1000) * $resolution->tolerance() * 2;
                    $longitude += (mt_rand(-1000, 1000) / 1000) * $resolution->tolerance() * 2;
                    $points[] = [$latitude, $longitude];
                }

                $expected = array_map(
                    static fn ($point): array => [$point->x, $point->y],
                    (new LibraryRadialDistance($points))->reduce($resolution->tolerance()),
                );

                self::assertSame($expected, RadialDistance::reduce($points, $resolution->tolerance()));
            }
        }
    }

    public function testKeepsFirstPointAndHandlesEmptyInput(): void
    {
        self::assertSame([], RadialDistance::reduce([], 0.001));
        self::assertSame([[1.0, 2.0]], RadialDistance::reduce([[1.0, 2.0], [1.0, 2.0]], 0.001));
    }

    public function testWorstCaseForTheLibraryRunsInLinearTime(): void
    {
        // Abwechselnd ein Punkt dicht am vorigen (fällt weg) und einer weit weg (bleibt):
        // Bei der Bibliothek kopiert danach jedes array_values() die ganze Liste.
        $points = [];

        for ($i = 0; $i < 200_000; ++$i) {
            $points[] = [53.0 + intdiv($i, 2) * 0.01 + ($i % 2) * 0.000001, 10.0];
        }

        $start = microtime(true);
        $reduced = RadialDistance::reduce($points, PolylineResolution::FINE->tolerance());

        self::assertCount(100_000, $reduced);
        self::assertLessThan(1.0, microtime(true) - $start);
    }
}
