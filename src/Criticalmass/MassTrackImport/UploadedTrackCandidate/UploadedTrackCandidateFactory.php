<?php declare(strict_types=1);

namespace App\Criticalmass\MassTrackImport\UploadedTrackCandidate;

use App\Criticalmass\MassTrackImport\Matching\GpxTrackReader;
use App\Criticalmass\MassTrackImport\Matching\TrackPoint;
use App\Criticalmass\Geo\Coord\Coord;
use App\Criticalmass\Geo\FitService\FitToGpxConverterInterface;
use App\Criticalmass\Geo\GeoUtil\GeoUtil;
use App\Criticalmass\Geo\GpxService\GpxServiceInterface;
use App\Criticalmass\Geo\GpxService\TrackPointSensors;
use App\Criticalmass\Geo\TcxService\TcxToGpxConverter;
use App\Entity\TrackImportCandidate;
use App\Entity\User;

/**
 * Builds a quellen-agnostic TrackImportCandidate from an uploaded GPX or FIT file.
 *
 * FIT is normalised to GPX (see FitToGpxConverter), so the stored file is always GPX
 * and the rest of the import pipeline (TrackDecider / FileTrackImporter) is unaffected
 * by the original upload format.
 */
class UploadedTrackCandidateFactory
{
    /** 01.01.2000 UTC; alles davor ist keine echte Aufzeichnung. */
    private const int EARLIEST_RECORDING = 946684800;

    private const MINIMUM_POINTS = 2;

    public function __construct(
        private readonly GpxServiceInterface $gpxService,
        private readonly FitToGpxConverterInterface $fitToGpxConverter,
        private readonly GpxTrackReader $reader,
        private readonly TcxToGpxConverter $tcxToGpxConverter,
    ) {
    }

    /**
     * @throws \RuntimeException if the file type is unsupported or the track is unusable
     */
    public function createFromUpload(string $filePath, string $originalName, User $user): ParsedTrackUpload
    {
        $format = TrackFileFormat::detect($originalName);

        if (null === $format) {
            throw new \RuntimeException(sprintf('Das Dateiformat von „%s“ wird nicht unterstützt — bitte lade GPX-, FIT- oder TCX-Dateien hoch, auch gepackt als .gz.', $originalName));
        }

        $readPath = TrackFileFormat::isCompressed($originalName) ? TrackFileFormat::decompress($filePath) : $filePath;

        try {
            $gpxFile = match ($format) {
                'fit' => $this->fitToGpxConverter->convertFileToGpxFile($readPath),
                'tcx' => $this->tcxToGpxConverter->convertFileToGpxFile($readPath),
                default => $this->gpxService->loadFromFile($readPath),
            };
        } catch (\Throwable $exception) {
            // phpGPX and the FIT parser throw arbitrary exceptions on corrupt files;
            // normalise them so callers only ever deal with the documented RuntimeException.
            throw new \RuntimeException(sprintf('Die Datei konnte nicht gelesen werden: %s', $exception->getMessage()), 0, $exception);
        } finally {
            if ($readPath !== $filePath) {
                @unlink($readPath);
            }
        }

        TrackPointSensors::normalize($gpxFile);

        if (count($gpxFile->tracks) === 0) {
            throw new \RuntimeException('Die Datei enthält keinen Track.');
        }

        // Alle Tracks und Segmente, der Zeit nach — Geräte teilen pausierte Aufzeichnungen auf.
        $points = $this->reader->points($gpxFile);

        if (count($points) < self::MINIMUM_POINTS) {
            throw new \RuntimeException('Der Track enthält keine verwertbaren GPS-Koordinaten mit Zeitstempeln und kann deshalb keiner Tour zugeordnet werden.');
        }

        $firstPoint = $points[0];
        $lastPoint = $points[count($points) - 1];

        // Gezeichnete oder ohne Zeit exportierte Strecken tragen Zeiten ab dem 01.01.1970.
        if ($firstPoint->timestamp < self::EARLIEST_RECORDING) {
            throw new NoRecordingTimeException('Die Datei enthält keine echte Aufzeichnungszeit und lässt sich keiner Tour zuordnen — lade sie direkt bei der Tour hoch.');
        }

        $hash = sha1_file($filePath);

        $candidate = new TrackImportCandidate();
        $candidate
            ->setUser($user)
            ->setSource(TrackImportCandidate::CANDIDATE_SOURCE_UPLOAD)
            ->setType('Ride')
            ->setName(mb_substr($this->reader->name($gpxFile) ?? $originalName, 0, 255))
            ->setOriginalName($originalName)
            ->setFileHash($hash !== false ? $hash : sha1($originalName))
            ->setStartDateTime((new \DateTime('@' . $firstPoint->timestamp))->setTimezone(new \DateTimeZone('UTC')))
            ->setStartCoord(new Coord($firstPoint->latitude, $firstPoint->longitude))
            ->setEndCoord(new Coord($lastPoint->latitude, $lastPoint->longitude))
            ->setElapsedTime($lastPoint->timestamp - $firstPoint->timestamp)
            ->setDistance($this->calculateDistance($points))
            ->setPolyline($this->encodePolyline($points));

        return new ParsedTrackUpload($candidate, $gpxFile->toXML()->saveXML(), $points, $this->reader->sport($gpxFile));
    }

    /**
     * @param list<TrackPoint> $points
     */
    private function calculateDistance(array $points): float
    {
        $distance = 0.0;
        $previous = $points[0];

        foreach ($points as $point) {
            $distance += GeoUtil::calculateDistanceFromCoords(
                $previous->latitude,
                $previous->longitude,
                $point->latitude,
                $point->longitude,
            );
            $previous = $point;
        }

        return $distance;
    }

    /**
     * @param list<TrackPoint> $points
     */
    private function encodePolyline(array $points): string
    {
        $coordinates = [];

        foreach ($points as $point) {
            $coordinates[] = [$point->latitude, $point->longitude];
        }

        return \Polyline::Encode($coordinates);
    }
}
