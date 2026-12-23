<?php declare(strict_types=1);

namespace App\Criticalmass\Geo\PointReduction;

/**
 * Begrenzt eine Punktliste auf eine Hoechstzahl, indem sie gleichmaessig
 * ausgeduennt wird. Erster und letzter Punkt bleiben immer erhalten.
 *
 * RadialDistance behaelt jeden Punkt, der weiter als die Toleranz vom
 * vorigen entfernt ist — die Laenge des Ergebnisses ist damit nicht
 * begrenzt. Ein Track im Zickzack mit Punkten im 120-m-Abstand ergab eine
 * grobe Polylinie mit Zehntausenden Punkten, die jeder anonyme Aufruf des
 * Routen-Overlays einer Stadt ausliefern musste (Fund G11).
 */
final class PointCap
{
    /**
     * @template T
     *
     * @param list<T> $points
     *
     * @return list<T>
     */
    public static function cap(array $points, int $maxPoints): array
    {
        $count = \count($points);

        if ($maxPoints < 2 || $count <= $maxPoints) {
            return $points;
        }

        $result = [];
        $step = ($count - 1) / ($maxPoints - 1);

        for ($index = 0; $index < $maxPoints; ++$index) {
            $result[] = $points[(int) round($index * $step)];
        }

        return $result;
    }
}
