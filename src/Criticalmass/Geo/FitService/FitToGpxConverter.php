<?php declare(strict_types=1);

namespace App\Criticalmass\Geo\FitService;

use App\Criticalmass\Geo\GpxService\TrackPointSensors;
use App\Criticalmass\Geo\TrackFile\NoGpsPointsException;
use App\Criticalmass\Geo\TrackFile\TrackFileLimits;
use phpGPX\Models\GpxFile;
use phpGPX\Models\Metadata;
use phpGPX\Models\Point;
use phpGPX\Models\Segment;
use phpGPX\Models\Track as GpxTrack;

/**
 * Converts Garmin FIT files into the same phpGPX model the rest of the application
 * already uses for GPX tracks.
 *
 * FIT uploads are normalised to GPX on ingest, so the entire downstream pipeline
 * (TrackEventSubscriber, GpxService, ValidTrackFile) stays untouched — mirroring the
 * approach the former Strava importer used (build a GpxFile, persist it as GPX,
 * dispatch TrackUploadedEvent).
 */
class FitToGpxConverter implements FitToGpxConverterInterface
{
    private readonly FitReader $fitReader;

    public function __construct(?FitReader $fitReader = null)
    {
        $this->fitReader = $fitReader ?? new FitReader();
    }

    public function convertFileToGpxFile(string $fitFilePath): GpxFile
    {
        return $this->convert($fitFilePath, true);
    }

    public function convertFileToSensorFile(string $fitFilePath): GpxFile
    {
        return $this->convert($fitFilePath, false);
    }

    private function convert(string $fitFilePath, bool $withPosition): GpxFile
    {
        // Lage in Grad, Zeitstempel als Unix-Zeit; Grenzen für Größe und Punktzahl prüft der Leser.
        $fit = $this->fitReader->readFile($fitFilePath);

        $records = $fit->records;

        // Each record field is keyed by the record's Unix timestamp. Iterating the
        // latitude array therefore yields the points in chronological (insertion) order.
        $latitudes = $records['position_lat'] ?? [];
        $longitudes = $records['position_long'] ?? [];
        $altitudes = $records['enhanced_altitude'] ?? ($records['altitude'] ?? []);
        // Messwerte der Sensoren; Tempo in m/s, wie GPX es erwartet.
        $speeds = $records['enhanced_speed'] ?? ($records['speed'] ?? []);
        $heartRates = $records['heart_rate'] ?? [];
        $cadences = $records['cadence'] ?? [];
        $temperatures = $records['temperature'] ?? [];
        $powers = $records['power'] ?? [];

        $points = [];
        $nodes = 0;

        if ($withPosition) {
            // Records without a GPS fix (indoor activities, pauses) carry no longitude — skip them.
            $timestamps = array_keys(array_intersect_key($latitudes, $longitudes));
        } else {
            $timestamps = array_keys($speeds + $heartRates + $cadences + $temperatures + $powers);
            sort($timestamps);
        }

        foreach ($timestamps as $timestamp) {
            // Dieselbe Grenze wie fuer hochgeladenes GPX: Eine FIT-Datei braucht je Messwert
            // wenige Byte, das XML daraus ein ganzes Element.
            $nodes += self::nodesPerPoint($timestamp, $altitudes, [$heartRates, $cadences, $temperatures, $speeds, $powers]);

            if ($nodes > TrackFileLimits::MAX_XML_NODES) {
                throw new \RuntimeException(TrackFileLimits::tooComplexMessage());
            }

            $point = new Point(Point::TRACKPOINT);

            if ($withPosition) {
                $point->latitude = (float) $latitudes[$timestamp];
                $point->longitude = (float) $longitudes[$timestamp];
            }

            $point->elevation = isset($altitudes[$timestamp]) ? (float) $altitudes[$timestamp] : null;
            // FIT-Zeitstempel sind Unix/UTC. `@<timestamp>` erzeugt eine DateTime
            // in UTC (unabhängig von der Server-Zeitzone), damit die minutengenaue
            // Ride-Auto-Zuordnung (DateTimeVoter) korrekt matcht.
            $point->time = new \DateTime('@' . (int) $timestamp);

            TrackPointSensors::apply(
                $point,
                heartRate: self::value($heartRates, $timestamp),
                cadence: self::value($cadences, $timestamp),
                temperature: self::value($temperatures, $timestamp),
                speedMetersPerSecond: self::value($speeds, $timestamp),
                power: self::value($powers, $timestamp),
            );

            $points[] = $point;
        }

        if (count($points) === 0) {
            throw $withPosition
                ? new NoGpsPointsException('FIT file contains no GPS track points (position_lat/position_long).')
                : new \RuntimeException('Die FIT-Datei enthält keine Messwerte.');
        }

        $segment = new Segment();
        $segment->points = $points;

        $gpxTrack = new GpxTrack();
        $gpxTrack->segments[] = $segment;

        // Sportart aus der Session, etwa „Cycling“ oder „Running“ — die Zuordnung sortiert Läufe aus.
        $gpxTrack->type = $fit->sport;

        $gpxFile = new GpxFile();
        $gpxFile->metadata = new Metadata();
        $gpxFile->metadata->time = clone $points[0]->time;
        $gpxFile->tracks[] = $gpxTrack;

        return $gpxFile;
    }

    /**
     * XML-Knoten, die aus einem Punkt werden: trkpt, lat, lon und time, dazu ele und je
     * Messwert ein Element samt den beiden umschliessenden.
     *
     * @param array<int|string, mixed>       $altitudes
     * @param list<array<int|string, mixed>> $sensors
     */
    private static function nodesPerPoint(int|string $timestamp, array $altitudes, array $sensors): int
    {
        $values = count(array_filter($sensors, static fn (array $sensor): bool => isset($sensor[$timestamp])));

        return 4 + (isset($altitudes[$timestamp]) ? 1 : 0) + ($values > 0 ? $values + 2 : 0);
    }

    /**
     * @param array<int|string, mixed> $values
     */
    private static function value(array $values, int|string $timestamp): ?float
    {
        $value = $values[$timestamp] ?? null;

        return is_numeric($value) ? (float) $value : null;
    }

    public function convertFileToXmlString(string $fitFilePath): string
    {
        return $this->convertFileToGpxFile($fitFilePath)->toXML()->saveXML();
    }
}
