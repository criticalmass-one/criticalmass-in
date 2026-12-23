<?php declare(strict_types=1);

namespace App\Criticalmass\TrackAnalysis;

/**
 * Teilt eine Strecke in gleich lange Stücke und mittelt Messwerte darin. Eine Stelle für
 * die Kurven einer Aufzeichnung und das Höhenprofil einer geplanten Route, damit beide
 * dieselbe Form haben — `track_analysis_controller.js` zeichnet beide.
 */
final class DistanceSeries
{
    /** Mehr Stücke zeichnet keine Kurve; mehr Punkte werden gemittelt. */
    public const int MAX_BUCKETS = 400;

    /**
     * Nie mehr Stücke als Punkte.
     */
    public static function buckets(int $points, int $max = self::MAX_BUCKETS): int
    {
        return max(1, min($max, $points));
    }

    /**
     * Die Kilometer in der Mitte jedes Stücks.
     *
     * @return list<float>
     */
    public static function distances(float $totalMeters, int $buckets): array
    {
        $distances = [];

        for ($bucket = 0; $bucket < $buckets; ++$bucket) {
            $distances[] = round(($bucket + 0.5) / $buckets * $totalMeters / 1000, 3);
        }

        return $distances;
    }

    /**
     * Der Mittelwert je Stück, null für Stücke ohne Wert. Ohne Strecke oder ohne einen
     * einzigen Wert gibt es keine Reihe: null.
     *
     * @param list<float>          $meters Strecke bis zu jedem Punkt, aufsteigend
     * @param list<float|int|null> $values ein Wert je Punkt
     *
     * @return list<float|null>|null
     */
    public static function means(array $meters, array $values, int $buckets): ?array
    {
        $total = [] !== $meters ? $meters[count($meters) - 1] : 0.0;

        if ($total <= 0 || $buckets < 1) {
            return null;
        }

        $sums = array_fill(0, $buckets, 0.0);
        $counts = array_fill(0, $buckets, 0);
        $any = false;

        foreach ($values as $index => $value) {
            if (null === $value) {
                continue;
            }

            $bucket = min($buckets - 1, (int) floor($meters[$index] / $total * $buckets));
            $sums[$bucket] += (float) $value;
            ++$counts[$bucket];
            $any = true;
        }

        if (!$any) {
            return null;
        }

        $means = [];

        for ($bucket = 0; $bucket < $buckets; ++$bucket) {
            $means[] = $counts[$bucket] > 0 ? round($sums[$bucket] / $counts[$bucket], 1) : null;
        }

        return $means;
    }
}
