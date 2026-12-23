<?php declare(strict_types=1);

namespace App\Criticalmass\Geo\GpxService;

use phpGPX\Helpers\SerializationHelper;
use phpGPX\Models\Extensions;
use phpGPX\Models\Extensions\TrackPointExtension;
use phpGPX\Models\GpxFile;
use phpGPX\Models\Point;

/**
 * Schreibt Messwerte von Fahrradcomputern (Herzfrequenz, Trittfrequenz, Temperatur, Tempo,
 * Leistung) so in einen GPX-Punkt, wie Garmin und Strava sie exportieren.
 *
 * Herzfrequenz, Trittfrequenz, Temperatur und Tempo gehen in die Garmin-TrackPointExtension.
 * Für Leistung kennt phpGPX kein Feld; sie steht deshalb als schlichtes `<power>` in den
 * Extensions, wie im GPX-Export von Strava. Andere Schreibweisen mit Präfix, etwa Garmins
 * `pwr:PowerInWatts`, schreibt phpGPX ohne Namensraum-Deklaration zurück — `normalize()`
 * führt sie auf `<power>` zurück und verwirft die übrigen, die sonst ungültiges XML ergäben.
 */
final class TrackPointSensors
{
    public const string POWER = 'power';

    private const array POWER_NAMES = ['power', 'powerinwatts', 'watts'];

    public static function apply(
        Point $point,
        ?float $heartRate = null,
        ?float $cadence = null,
        ?float $temperature = null,
        ?float $speedMetersPerSecond = null,
        ?float $power = null,
    ): void {
        if (null !== $heartRate || null !== $cadence || null !== $temperature || null !== $speedMetersPerSecond) {
            $extension = new TrackPointExtension();
            $extension->hr = $extension->heartRate = $heartRate;
            $extension->cad = $extension->cadence = $cadence;
            $extension->aTemp = $extension->avgTemperature = $temperature;
            $extension->speed = null !== $speedMetersPerSecond ? round($speedMetersPerSecond, 3) : null;

            self::extensions($point)->trackPointExtension = $extension;
        }

        if (null !== $power) {
            self::extensions($point)->unsupported[self::POWER] = (string) (int) round($power);
        }
    }

    public static function normalize(GpxFile $gpxFile): void
    {
        foreach ($gpxFile->tracks as $track) {
            foreach ($track->segments as $segment) {
                foreach ($segment->points as $point) {
                    if (null === $point->extensions || [] === $point->extensions->unsupported) {
                        continue;
                    }

                    $unsupported = [];

                    foreach ($point->extensions->unsupported as $key => $value) {
                        $name = str_contains((string) $key, ':') ? substr((string) $key, strrpos((string) $key, ':') + 1) : (string) $key;

                        if (in_array(strtolower($name), self::POWER_NAMES, true)) {
                            $unsupported[self::POWER] ??= $value;
                        } elseif (!str_contains((string) $key, ':')) {
                            $unsupported[$key] = $value;
                        }
                    }

                    $point->extensions->unsupported = $unsupported;
                }
            }
        }
    }

    /**
     * Alle Messwerte eines Punktes, wie apply() sie geschrieben hat; Tempo in m/s.
     *
     * @return array{heartRate: ?float, cadence: ?float, temperature: ?float, speed: ?float, power: ?float}
     */
    public static function values(Point $point): array
    {
        // Über die Serialisierung gelesen, wie im TrackAnalyzer: phpGPX dokumentiert die
        // Erweiterungen als nie leer, bei Punkten ohne Messwerte sind sie es aber.
        $extensions = SerializationHelper::serialize($point->extensions);
        $sensors = is_array($extensions) && is_array($extensions['trackpoint'] ?? null) ? $extensions['trackpoint'] : [];

        return [
            'heartRate' => self::number($sensors['hr'] ?? null),
            'cadence' => self::number($sensors['cad'] ?? null),
            'temperature' => self::number($sensors['aTemp'] ?? null),
            'speed' => self::number($sensors['speed'] ?? null),
            'power' => self::power($point),
        ];
    }

    private static function number(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    /**
     * Leistung in Watt; gelesen wird die Schreibweise, die apply() und normalize() hinterlassen.
     */
    public static function power(Point $point): ?float
    {
        $value = $point->extensions?->unsupported[self::POWER] ?? null;

        return is_numeric($value) ? (float) $value : null;
    }

    private static function extensions(Point $point): Extensions
    {
        // phpGPX dokumentiert das Feld als nie leer, es ist aber null bis zur ersten Erweiterung.
        return $point->extensions ??= new Extensions(); // @phpstan-ignore nullCoalesce.property
    }
}
