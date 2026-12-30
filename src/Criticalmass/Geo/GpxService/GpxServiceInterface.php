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

    /**
     * Sucht Stellen unter den Punkten der ganzen Datei, auch den abgeschnittenen.
     *
     * @param array<int, array{latitude: float, longitude: float}> $positions
     *
     * @return array<int, bool> je Schluessel, ob die Stelle im Bereich des Tracks liegt; ohne Eintrag ist sie kein Punkt des Tracks
     *
     * @throws \RuntimeException wenn die Datei fehlt
     */
    public function matchPositions(Track $track, array $positions): array;

    /**
     * Der naechste Punkt im Bereich des Tracks zu jeder Stelle, hoechstens $maxMeters entfernt.
     *
     * @param array<int, array{latitude: float, longitude: float}> $positions
     *
     * @return array<int, array{latitude: float, longitude: float}> je Schluessel; ohne Eintrag liegt kein Punkt so nah
     *
     * @throws \RuntimeException wenn die Datei fehlt
     */
    public function nearestPositions(Track $track, array $positions, float $maxMeters): array;

    public function generatePolylineAtResolution(Track $track, PolylineResolution $resolution): string;

    public function calculateDistance(Track $track): float;

    public function generateLatLngList(Track $track, int $sampleWidth = 10): string;

    public function generateSimpleLatLngList(Track $track, int $sampleWidth = 10): string;

    public function getStartDateTime(Track $track): ?\DateTime;

    public function getEndDateTime(Track $track): ?\DateTime;

    public function shiftTimeAndSave(Track $track, \DateInterval $interval): void;

    /**
     * Wirft den gemerkten Punktindex des Tracks weg. Vor dem Loeschen der Datei aufrufen:
     * Der Schluessel haengt an ihrer Aenderungszeit und Groesse.
     */
    public function forgetPointIndex(int $trackId, ?string $trackFilename): void;
}
