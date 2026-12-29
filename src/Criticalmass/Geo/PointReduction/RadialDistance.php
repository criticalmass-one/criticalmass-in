<?php declare(strict_types=1);

namespace App\Criticalmass\Geo\PointReduction;

/**
 * Radial-Distance-Vereinfachung in linearer Zeit.
 *
 * Liefert dieselben Punkte wie PointReduction\Algorithms\RadialDistance aus
 * emcconville/point-reduction-algorithms: Ein Punkt fällt weg, wenn er näher als die
 * Toleranz am zuletzt behaltenen Punkt liegt. Die Bibliothek ruft aber nach jedem
 * behaltenen Punkt array_values() über die ganze Liste — liegen die Punkte weiter
 * auseinander als die Toleranz, wird daraus quadratische Laufzeit (100.000 Punkte:
 * rund 24 Sekunden je Auflösung).
 */
final class RadialDistance
{
    /**
     * @param iterable<array{0: float, 1: float}> $points [x, y], hier [Breite, Länge]
     *
     * @return list<array{0: float, 1: float}>
     */
    public static function reduce(iterable $points, float $tolerance): array
    {
        $reduced = [];
        $sentinel = null;

        foreach ($points as $point) {
            $point = [$point[0], $point[1]];

            // Dieselbe Rechnung wie die Bibliothek, damit auch die Grenzfälle gleich ausgehen.
            if (null !== $sentinel && sqrt(pow($sentinel[0] - $point[0], 2) + pow($sentinel[1] - $point[1], 2)) < $tolerance) {
                continue;
            }

            $reduced[] = $point;
            $sentinel = $point;
        }

        return $reduced;
    }
}
