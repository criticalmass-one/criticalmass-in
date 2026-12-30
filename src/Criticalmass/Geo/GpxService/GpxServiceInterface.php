<?php declare(strict_types=1);

namespace App\Criticalmass\Geo\GpxService;

use App\Entity\Track;
use App\Enum\PolylineResolution;
use phpGPX\Models\GpxFile;
use phpGPX\Models\Point;

interface GpxServiceInterface
{
    public function loadFromFile(string $path): GpxFile;

    public function loadFromTrack(Track $track): GpxFile;

    /**
     * @return Point[]
     */
    public function getPoints(Track $track): array;

    /**
     * @return Point[]
     */
    public function getPointsInRange(Track $track): array;

    /**
     * @return Point[]
     */
    public function getPointsFromGpxFile(GpxFile $gpxFile): array;

    /**
     * @param Point[] $points
     */
    public function generatePolylineFromPoints(array $points, PolylineResolution $resolution): string;

    /**
     * @param Point[] $points
     */
    public function calculateDistanceFromPoints(array $points): float;

    /**
     * @param Point[] $points
     */
    public function generateLatLngListFromPoints(array $points, int $sampleWidth = 10): string;

    public function findPointAtTime(Track $track, \DateTimeInterface $dateTime, ?\DateTimeZone $timeZone = null): ?Point;

    public function generatePolylineAtResolution(Track $track, PolylineResolution $resolution): string;

    public function calculateDistance(Track $track): float;

    public function generateLatLngList(Track $track, int $sampleWidth = 10): string;

    public function generateSimpleLatLngList(Track $track, int $sampleWidth = 10): string;

    public function getStartDateTime(Track $track): ?\DateTime;

    public function getEndDateTime(Track $track): ?\DateTime;

    public function shiftTimeAndSave(Track $track, \DateInterval $interval): void;

    /**
     * @param array<array{float, float}> $latLngData
     * @param array<float> $altitudeData
     * @param array<int> $timeData
     */
    public function createGpxFromStravaStream(
        array $latLngData,
        array $altitudeData,
        array $timeData,
        \DateTime $startDateTime
    ): GpxFile;

    /**
     * Wirft den gemerkten Punktindex des Tracks weg. Vor dem Loeschen der Datei aufrufen:
     * Der Schluessel haengt an ihrer Aenderungszeit und Groesse.
     */
    public function forgetPointIndex(int $trackId, ?string $trackFilename): void;

    public function toXmlString(GpxFile $gpxFile): string;
}
