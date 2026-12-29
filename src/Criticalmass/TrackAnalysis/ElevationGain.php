<?php declare(strict_types=1);

namespace App\Criticalmass\TrackAnalysis;

/**
 * Summiert die Anstiege einer Höhenreihe. Eine Stelle für Aufzeichnungen und geplante
 * Routen, damit dieselbe Strecke überall denselben Anstieg zeigt.
 */
final class ElevationGain
{
    /** Höhenänderungen unter dieser Schwelle sind Rauschen. */
    public const float THRESHOLD_METERS = 3.0;

    /**
     * Summe der Anstiege in Metern; Punkte ohne Höhe zählen nicht, und ohne jede Höhe
     * ist das Ergebnis null.
     *
     * @param iterable<float|null> $elevations
     */
    public static function sum(iterable $elevations): ?float
    {
        $reference = null;
        $gain = 0.0;

        foreach ($elevations as $elevation) {
            if (null === $elevation) {
                continue;
            }

            if (null === $reference) {
                $reference = $elevation;

                continue;
            }

            $difference = $elevation - $reference;

            if ($difference >= self::THRESHOLD_METERS) {
                $gain += $difference;
                $reference = $elevation;
            } elseif ($difference <= -self::THRESHOLD_METERS) {
                $reference = $elevation;
            }
        }

        return null !== $reference ? $gain : null;
    }
}
