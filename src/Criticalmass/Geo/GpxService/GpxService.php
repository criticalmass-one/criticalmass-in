<?php declare(strict_types=1);

namespace App\Criticalmass\Geo\GpxService;

use App\Entity\Track;
use App\Enum\PolylineResolution;
use phpGPX\Models\GpxFile;
use phpGPX\Models\Point;
use phpGPX\phpGPX;
use App\Criticalmass\Geo\PointReduction\PointCap;
use App\Criticalmass\Geo\PointReduction\RadialDistance;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

class GpxService implements GpxServiceInterface
{
    private const LAT_LNG_LIST_SAMPLE_WIDTH = 10;

    /** Ändert sich der Aufbau des Punktindex, wird diese Zahl erhöht. */
    private const int POINT_INDEX_VERSION = 1;

    /** Je Punkt: Unix-Zeit (int64), Breite und Länge (double, little-endian) — 24 Byte. */
    private const string POINT_INDEX_FORMAT = 'qee';

    private const string POINT_INDEX_UNPACK = 'qtime/elatitude/elongitude';

    private const int POINT_INDEX_BYTES = 24;

    /** Steht im Index für einen Punkt ohne Zeitstempel. */
    private const int POINT_INDEX_NO_TIME = PHP_INT_MIN;

    public function __construct(
        private readonly ParameterBagInterface $parameterBag,
        private readonly ?CacheInterface $cache = null,
    ) {
    }

    public function loadFromFile(string $path): GpxFile
    {
        // phpGPX meldet eine fehlende Datei nur als PHP-Warnung und rechnet mit leerem Inhalt weiter.
        if (!is_file($path)) {
            throw new \RuntimeException(sprintf('GPX file %s missing', basename($path)));
        }

        $phpGpx = new phpGPX();

        return $phpGpx->load($path);
    }

    public function loadFromTrack(Track $track): GpxFile
    {
        return $this->loadFromFile($this->trackFilePath($track));
    }

    private function trackFilePath(Track $track): string
    {
        return $this->filePath((string) $track->getTrackFilename());
    }

    private function filePath(string $trackFilename): string
    {
        return sprintf('%s/%s', $this->parameterBag->get('upload_destination.track'), $trackFilename);
    }

    public function forgetPointIndex(int $trackId, ?string $trackFilename): void
    {
        $key = $this->pointIndexKey($trackId, $trackFilename);

        if (null !== $key) {
            $this->cache?->delete($key);
        }
    }

    /**
     * Zeit und Lage aller Punkte der Datei als Binärstring, je Dateistand gemerkt.
     *
     * 24 Byte je Punkt statt eines phpGPX-Objekts von rund 1 KB: Ein Track mit 200.000
     * Punkten braucht 4,8 MB, gelesen ist das in Millisekunden statt Sekunden.
     */
    private function pointIndex(Track $track): string
    {
        // Ohne Datei gibt es keine Punkte; ein Foto-Upload darf daran nicht scheitern.
        if (!is_file($this->trackFilePath($track))) {
            return '';
        }

        $key = $this->pointIndexKey($track->getId(), $track->getTrackFilename());

        if (null === $this->cache || null === $key) {
            return $this->buildPointIndex($track);
        }

        return $this->cache->get($key, function (ItemInterface $item) use ($track): string {
            $item->expiresAfter(60 * 60 * 24 * 30);

            return $this->buildPointIndex($track);
        });
    }

    private function buildPointIndex(Track $track): string
    {
        $index = '';

        foreach ($this->getPoints($track) as $point) {
            $index .= pack(self::POINT_INDEX_FORMAT, $point->time ? $point->time->getTimestamp() : self::POINT_INDEX_NO_TIME, (float) $point->latitude, (float) $point->longitude);
        }

        return $index;
    }

    /**
     * Track-ID, Dateiname, Änderungszeit und Größe: Ein neuer Upload bekommt einen neuen
     * Namen, das Verschieben der Zeit schreibt die Datei neu.
     */
    private function pointIndexKey(?int $id, ?string $filename): ?string
    {
        if (null === $id || null === $filename || '' === $filename) {
            return null;
        }

        $path = $this->filePath($filename);
        clearstatcache(true, $path);
        $modified = @filemtime($path);
        $size = @filesize($path);

        if (false === $modified || false === $size) {
            return null;
        }

        return sprintf('gpx_point_index_%d_%d_%s_%d_%d', self::POINT_INDEX_VERSION, $id, sha1($filename), $modified, $size);
    }

    /**
     * @return array{0: int, 1: float, 2: float} Zeit, Breite, Länge
     */
    private static function indexEntry(string $index, int $position): array
    {
        /** @var array{time: int, latitude: float, longitude: float} $entry */
        $entry = unpack(self::POINT_INDEX_UNPACK, $index, $position * self::POINT_INDEX_BYTES);

        return [$entry['time'], $entry['latitude'], $entry['longitude']];
    }

    private static function indexPoint(string $index, int $position): Point
    {
        [$timestamp, $latitude, $longitude] = self::indexEntry($index, $position);

        $point = new Point(Point::TRACKPOINT);
        $point->latitude = $latitude;
        $point->longitude = $longitude;
        $point->time = self::POINT_INDEX_NO_TIME === $timestamp ? null : new \DateTime(sprintf('@%d', $timestamp));

        return $point;
    }

    /**
     * Anfang und Ende (exklusiv) des Bereichs, genau wie array_slice($points, $start, $end - $start + 1).
     *
     * @return array{0: int, 1: int}
     */
    private static function sliceBounds(int $count, int $startPoint, int $endPoint): array
    {
        $first = $startPoint < 0 ? max(0, $count + $startPoint) : min($startPoint, $count);
        $length = $endPoint - $startPoint + 1;
        $stop = $length < 0 ? max($first, $count + $length) : min($count, $first + $length);

        return [$first, $stop];
    }

    /**
     * @return Point[]
     */
    public function getPoints(Track $track): array
    {
        return $this->getPointsFromGpxFile($this->loadFromTrack($track));
    }

    /**
     * Alle Punkte aller Tracks und Segmente, in der Reihenfolge der Datei.
     *
     * Bewusst nicht über phpGPX' Track::getPoints(): Das hängt die Segmente per
     * array_merge() aneinander und braucht bei vielen Segmenten quadratische Zeit.
     *
     * @return Point[]
     */
    public function getPointsFromGpxFile(GpxFile $gpxFile): array
    {
        $points = [];

        foreach ($gpxFile->tracks as $gpxTrack) {
            foreach ($gpxTrack->segments as $segment) {
                foreach ($segment->points as $point) {
                    $points[] = $point;
                }
            }
        }

        return $points;
    }

    /**
     * Returns points within the track's startPoint and endPoint range.
     *
     * @return Point[]
     */
    public function getPointsInRange(Track $track): array
    {
        $allPoints = $this->getPoints($track);

        $startPoint = $track->getStartPoint();
        $endPoint = $track->getEndPoint();

        return array_slice($allPoints, $startPoint, $endPoint - $startPoint + 1);
    }

    /**
     * Binäre Suche nach dem Punkt, der der Zeit am nächsten liegt.
     *
     * Läuft über den Punktindex statt über die GPX-Datei: Beim Foto-Upload auf der
     * Tourseite wird jedes Foto ohne GPS-Daten so verortet. Vorher las das je Foto die
     * ganze Datei, bei einem großen Track mehrere Sekunden.
     *
     * Der zurückgegebene Punkt trägt nur Lage und Zeit (UTC).
     */
    public function findPointAtTime(Track $track, \DateTimeInterface $dateTime, ?\DateTimeZone $timeZone = null): ?Point
    {
        $index = $this->pointIndex($track);
        [$first, $stop] = self::sliceBounds(intdiv(strlen($index), self::POINT_INDEX_BYTES), $track->getStartPoint(), $track->getEndPoint());

        if ($stop <= $first) {
            return null;
        }

        $targetTimestamp = $dateTime->getTimestamp();

        $left = $first;
        $right = $stop - 1;

        while ($left <= $right) {
            $mid = intdiv($left + $right, 2);
            [$pointTimestamp] = self::indexEntry($index, $mid);

            if (self::POINT_INDEX_NO_TIME === $pointTimestamp) {
                return null;
            }

            if ($pointTimestamp === $targetTimestamp) {
                return self::indexPoint($index, $mid);
            }

            if ($pointTimestamp < $targetTimestamp) {
                $left = $mid + 1;
            } else {
                $right = $mid - 1;
            }
        }

        // Return the closest point
        if ($left >= $stop) {
            return self::indexPoint($index, $stop - 1);
        }

        if ($right < $first) {
            return self::indexPoint($index, $first);
        }

        [$leftTimestamp] = self::indexEntry($index, $left);
        [$rightTimestamp] = self::indexEntry($index, $right);

        if (self::POINT_INDEX_NO_TIME === $leftTimestamp || self::POINT_INDEX_NO_TIME === $rightTimestamp) {
            return null;
        }

        return abs($leftTimestamp - $targetTimestamp) < abs($rightTimestamp - $targetTimestamp) ? self::indexPoint($index, $left) : self::indexPoint($index, $right);
    }

    public function matchPositions(Track $track, array $positions): array
    {
        if (!is_file($this->trackFilePath($track))) {
            throw new \RuntimeException('Track file is missing.');
        }

        $wanted = [];

        foreach ($positions as $key => $position) {
            $wanted[self::positionKey($position['latitude'], $position['longitude'])][] = $key;
        }

        $index = $this->pointIndex($track);
        $count = intdiv(strlen($index), self::POINT_INDEX_BYTES);
        [$first, $stop] = self::sliceBounds($count, $track->getStartPoint(), $track->getEndPoint());
        $matches = [];

        for ($position = 0; $position < $count; ++$position) {
            [, $latitude, $longitude] = self::indexEntry($index, $position);

            foreach ($wanted[self::positionKey($latitude, $longitude)] ?? [] as $key) {
                $matches[$key] = ($matches[$key] ?? false) || ($position >= $first && $position < $stop);
            }
        }

        return $matches;
    }

    public function nearestPositions(Track $track, array $positions, float $maxMeters): array
    {
        if (!is_file($this->trackFilePath($track))) {
            throw new \RuntimeException('Track file is missing.');
        }

        // Nach Breite in Baender so hoch wie der Abstand sortiert: Je Punkt bleiben nur
        // die Stellen im eigenen und in den beiden benachbarten Baendern zu vergleichen.
        $metersPerDegree = 111_320.0;
        $band = $maxMeters / $metersPerDegree;
        $bands = [];

        foreach ($positions as $key => $position) {
            $middle = (int) floor($position['latitude'] / $band);
            $scale = cos(deg2rad($position['latitude']));

            foreach ([$middle - 1, $middle, $middle + 1] as $row) {
                $bands[$row][$key] = [$position['latitude'], $position['longitude'], $scale];
            }
        }

        $index = $this->pointIndex($track);
        [$first, $stop] = self::sliceBounds(intdiv(strlen($index), self::POINT_INDEX_BYTES), $track->getStartPoint(), $track->getEndPoint());
        $distances = [];
        $nearest = [];

        for ($position = $first; $position < $stop; ++$position) {
            [, $latitude, $longitude] = self::indexEntry($index, $position);

            foreach ($bands[(int) floor($latitude / $band)] ?? [] as $key => [$wantedLatitude, $wantedLongitude, $scale]) {
                $distance = $metersPerDegree * hypot($latitude - $wantedLatitude, ($longitude - $wantedLongitude) * $scale);

                if ($distance <= $maxMeters && $distance < ($distances[$key] ?? INF)) {
                    $distances[$key] = $distance;
                    $nearest[$key] = ['latitude' => $latitude, 'longitude' => $longitude];
                }
            }
        }

        return $nearest;
    }

    /** Sechs Nachkommastellen, etwa zehn Zentimeter: So weit geben auch Formulare eine Stelle unveraendert zurueck. */
    private static function positionKey(float $latitude, float $longitude): string
    {
        return sprintf('%.6F,%.6F', $latitude, $longitude);
    }

    public function generatePolylineAtResolution(Track $track, PolylineResolution $resolution): string
    {
        return $this->generatePolylineFromPoints($this->getPointsInRange($track), $resolution);
    }

    public function generatePolylineFromPoints(array $points, PolylineResolution $resolution): string
    {
        $reduced = RadialDistance::reduce($this->pointsToArray($points), $resolution->tolerance());

        return \Polyline::Encode(PointCap::cap($reduced, $resolution->maxPoints()));
    }

    /**
     * Calculates the total distance of the track in kilometers.
     */
    public function calculateDistance(Track $track): float
    {
        return $this->calculateDistanceFromPoints($this->getPointsInRange($track));
    }

    public function calculateDistanceFromPoints(array $points): float
    {
        $points = array_values($points);

        if (count($points) <= 1) {
            return 0.0;
        }

        $distance = 0.0;
        $prevPoint = $points[0];

        for ($i = 1; $i < count($points); $i++) {
            $currentPoint = $points[$i];
            $distance += $this->calculateDistanceBetweenPoints(
                $prevPoint->latitude,
                $prevPoint->longitude,
                $currentPoint->latitude,
                $currentPoint->longitude
            );
            $prevPoint = $currentPoint;
        }

        return $distance;
    }

    /**
     * Generates a JSON-encoded lat/lng list for frontend consumption.
     * Samples every N points for reduced payload size.
     */
    public function generateLatLngList(Track $track, int $sampleWidth = self::LAT_LNG_LIST_SAMPLE_WIDTH): string
    {
        return $this->generateLatLngListFromPoints($this->getPointsInRange($track), $sampleWidth);
    }

    public function generateLatLngListFromPoints(array $points, int $sampleWidth = self::LAT_LNG_LIST_SAMPLE_WIDTH): string
    {
        $result = [];
        foreach (array_values($points) as $index => $point) {
            if ($index % $sampleWidth === 0) {
                $result[] = sprintf('[%s,%s]', $point->latitude, $point->longitude);
            }
        }

        return '[' . implode(',', $result) . ']';
    }

    /**
     * Returns the start datetime from track stats.
     */
    public function getStartDateTime(Track $track): ?\DateTime
    {
        $points = $this->getPointsInRange($track);

        if (empty($points)) {
            return null;
        }

        $firstPoint = reset($points);

        return $firstPoint->time ? \DateTime::createFromInterface($firstPoint->time) : null;
    }

    /**
     * Returns the end datetime from track stats.
     */
    public function getEndDateTime(Track $track): ?\DateTime
    {
        $points = $this->getPointsInRange($track);

        if (empty($points)) {
            return null;
        }

        $lastPoint = end($points);

        return $lastPoint->time ? \DateTime::createFromInterface($lastPoint->time) : null;
    }

    /**
     * Converts phpGPX Points to an array format suitable for polyline encoding.
     *
     * @param Point[] $points
     * @return array<array{float, float}>
     */
    private function pointsToArray(array $points): array
    {
        $pointList = [];

        foreach ($points as $point) {
            $pointList[] = [$point->latitude, $point->longitude];
        }

        return $pointList;
    }

    /**
     * Generates a simple lat/lng list from all points (not just range).
     * Used for track range editing.
     *
     * Aus dem Punktindex: Die Seite zum Zuschneiden las sonst bei jedem Aufruf die ganze
     * GPX-Datei, ohne Begrenzer und ohne Cache.
     */
    public function generateSimpleLatLngList(Track $track, int $sampleWidth = self::LAT_LNG_LIST_SAMPLE_WIDTH): string
    {
        $index = $this->pointIndex($track);
        $count = intdiv(strlen($index), self::POINT_INDEX_BYTES);

        $result = [];
        for ($position = 0; $position < $count; $position += max(1, $sampleWidth)) {
            [, $latitude, $longitude] = self::indexEntry($index, $position);
            $result[] = sprintf('[%s,%s]', $latitude, $longitude);
        }

        return '[' . implode(',', $result) . ']';
    }

    /**
     * Shifts all timestamps in a track by the given interval and saves the GPX file.
     */
    public function shiftTimeAndSave(Track $track, \DateInterval $interval): void
    {
        $gpxFile = $this->loadFromTrack($track);

        foreach ($gpxFile->tracks as $gpxTrack) {
            foreach ($gpxTrack->segments as $segment) {
                foreach ($segment->points as $point) {
                    if ($point->time) {
                        $newTime = clone $point->time;
                        $newTime->add($interval);
                        $point->time = $newTime;
                    }
                }
            }
        }

        $staleIndexKey = $this->pointIndexKey($track->getId(), $track->getTrackFilename());

        $gpxFile->save($this->trackFilePath($track), phpGPX::XML_FORMAT);

        // Der Index hängt an Änderungszeit und Größe der Datei; beides kann nach dem
        // Verschieben gleich bleiben (dieselbe Sekunde, gleich lange Zeitstempel).
        if (null !== $this->cache && null !== $staleIndexKey) {
            $this->cache->delete($staleIndexKey);
        }
    }

    /**
     * Simplified distance calculation between two coordinates.
     * Returns distance in kilometers.
     */
    private function calculateDistanceBetweenPoints(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $dx = 71.5 * ($lon1 - $lon2);
        $dy = 111.3 * ($lat1 - $lat2);

        return sqrt($dx * $dx + $dy * $dy);
    }
}
