<?php declare(strict_types=1);

namespace App\Criticalmass\Activity;

use App\Criticalmass\Activity\Power\PowerCurveCalculator;
use App\Criticalmass\Activity\Sensor\SensorAnalyzer;
use App\Criticalmass\Activity\Sensor\SensorRecordingCodec;
use App\Criticalmass\Geo\TrackFile\NoGpsPointsException;
use App\Criticalmass\Geo\TrackFile\TrackFileNormalizer;
use App\Criticalmass\MassTrackImport\Matching\GpxTrackReader;
use App\Criticalmass\MassTrackImport\UploadedTrackCandidate\TrackFileFormat;
use App\Criticalmass\TrackAnalysis\TrackAnalyzer;
use App\Entity\Activity;
use App\Entity\User;
use App\Enum\ActivitySport;
use App\Enum\PolylineResolution;
use App\Repository\ActivityRepository;
use Doctrine\ORM\EntityManagerInterface;
use phpGPX\Models\GpxFile;
use phpGPX\Models\Point;
use phpGPX\Models\Segment;
use phpGPX\Models\Track;
use PointReduction\Algorithms\RadialDistance;

/**
 * Macht aus einer aufgezeichneten Datei (GPX, FIT, TCX, auch als .gz) eine Aktivität:
 * wandelt sie in GPX, rechnet die Kennzahlen aus und legt die Datei gepackt ab. Ohne GPS
 * (Rolle, Halle) bleiben Dauer und Messwerte; Karte und Startpunkt fehlen dann.
 *
 * Schreibt die Aktivität in den EntityManager, ohne zu flushen — der Aufrufer bestimmt,
 * wie viele er auf einmal wegschreibt.
 */
class ActivityImporter
{
    /** 01.01.2000 UTC; alles davor ist keine echte Aufzeichnung. */
    private const int EARLIEST_RECORDING = 946684800;

    public function __construct(
        private readonly TrackFileNormalizer $normalizer,
        private readonly GpxPointReader $pointReader,
        private readonly GpxTrackReader $trackReader,
        private readonly TrackAnalyzer $analyzer,
        private readonly PowerCurveCalculator $powerCurveCalculator,
        private readonly SensorAnalyzer $sensorAnalyzer,
        private readonly SensorRecordingCodec $sensorCodec,
        private readonly ActivityFileStorage $storage,
        private readonly ActivityRepository $activityRepository,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function import(User $user, string $filePath, string $originalName, ActivityMetadata $metadata): ActivityImportResult
    {
        if (null === TrackFileFormat::detect($originalName)) {
            return ActivityImportResult::rejected('Dateiformat wird nicht unterstützt');
        }

        $fileHash = @sha1_file($filePath);

        if (false === $fileHash) {
            return ActivityImportResult::rejected('Datei nicht lesbar');
        }

        if (null !== $metadata->externalId && $this->activityRepository->existsForExternalId($user, $metadata->source, $metadata->externalId)) {
            return ActivityImportResult::duplicate();
        }

        // Mit Zeitfenster steht erst nach dem Lesen fest, ob die Datei ganz oder nur in Teilen zählt.
        if (null === $metadata->window && $this->isKnown($user, $fileHash)) {
            return ActivityImportResult::duplicate();
        }

        $hasPosition = true;

        try {
            try {
                $gpxFile = $this->pointReader->parse($this->normalizer->normalize($filePath, $originalName)->gpxXml);
                $points = $this->pointReader->points($gpxFile);
                $isCut = $this->cut($gpxFile, $points, $metadata->window);
                $analysis = $this->analyzer->analyze($points);
            } catch (NoGpsPointsException) {
                $hasPosition = false;
                $gpxFile = $this->normalizer->loadSensorFile($filePath, $originalName);
                $points = array_values($gpxFile->tracks[0]->segments[0]->points);
                $isCut = $this->cut($gpxFile, $points, $metadata->window);
                $analysis = $this->sensorAnalyzer->analyze($points);
            }
        } catch (\Throwable $exception) {
            return ActivityImportResult::rejected('Datei nicht lesbar: ' . mb_substr($exception->getMessage(), 0, 120));
        }

        if (null === $analysis) {
            return ActivityImportResult::rejected('keine Messpunkte mit Zeit');
        }

        if (null !== $metadata->window) {
            if ($isCut) {
                // Mehrere Aktivitäten können Ausschnitte derselben Datei sein.
                $fileHash = sha1(sprintf('%s:%d:%d', $fileHash, $metadata->window->start, $metadata->window->end));
            }

            if ($this->isKnown($user, $fileHash)) {
                return ActivityImportResult::duplicate();
            }
        }

        $start = $points[0];

        if ($start->time->getTimestamp() < self::EARLIEST_RECORDING) {
            return ActivityImportResult::rejected('keine echte Aufzeichnungszeit');
        }

        $numbers = $metadata->numbers;
        $elevationGain = $numbers->elevationGain ?? $analysis->elevationGain;
        $averageSpeed = $numbers->averageSpeed ?? $analysis->averageSpeedKmh;
        $maxSpeed = $numbers->maxSpeed ?? $analysis->maxSpeedKmh;

        $activity = (new Activity())
            ->setUser($user)
            ->setStartedAt((new \DateTime('@' . $start->time->getTimestamp()))->setTimezone(new \DateTimeZone('UTC')))
            ->setTimezone($metadata->timezone)
            ->setSport(ActivitySport::fromLabel($metadata->sport ?? $this->trackReader->sport($gpxFile)))
            ->setTitle($metadata->title ?? $this->trackReader->name($gpxFile))
            ->setDistance(round($numbers->distance ?? $analysis->distanceKm, 3))
            ->setElapsedSeconds($numbers->elapsedSeconds ?? $analysis->elapsedSeconds)
            ->setMovingSeconds($numbers->movingSeconds ?? $analysis->movingSeconds)
            ->setElevationGain(null !== $elevationGain ? round($elevationGain, 1) : null)
            ->setAverageSpeed(null !== $averageSpeed ? round($averageSpeed, 2) : null)
            ->setMaxSpeed(null !== $maxSpeed ? round($maxSpeed, 2) : null)
            ->setAverageHeartRate(isset($analysis->heartRate['average']) ? round($analysis->heartRate['average'], 1) : null)
            ->setMaxHeartRate($analysis->heartRate['max'] ?? null)
            ->setAveragePower(isset($analysis->power['average']) ? round($analysis->power['average'], 1) : null)
            ->setMaxPower($analysis->power['max'] ?? null)
            ->setPowerCurve($this->powerCurveCalculator->calculate($points))
            ->setPolyline($hasPosition ? $this->encodePolyline($points) : null)
            ->setStart($hasPosition ? (float) $start->latitude : null, $hasPosition ? (float) $start->longitude : null)
            ->setFileHash($fileHash)
            ->setSource($metadata->source)
            ->setExternalId($metadata->externalId)
            ->setFilename($hasPosition
                ? $this->storage->write($user, $fileHash, (string) $gpxFile->toXML()->saveXML())
                : $this->storage->writeSensors($user, $fileHash, $this->sensorCodec->encode($points)));

        $this->entityManager->persist($activity);

        return ActivityImportResult::created($activity);
    }

    /**
     * Nimmt alles außerhalb des Zeitfensters aus Datei und Punktliste. Bliebe dabei nichts
     * Brauchbares übrig, passen Fenster und Datei nicht zusammen — dann zählt die ganze Datei.
     *
     * @param list<Point> $points der Zeit nach sortiert
     *
     * @return bool ob geschnitten wurde
     */
    private function cut(GpxFile $gpxFile, array &$points, ?TimeWindow $window): bool
    {
        if (null === $window || [] === $points || !$window->cuts($points[0]->time->getTimestamp(), $points[count($points) - 1]->time->getTimestamp())) {
            return false;
        }

        $inside = static fn (Point $point): bool => $point->time instanceof \DateTimeInterface && $window->contains($point->time->getTimestamp());
        $remaining = array_values(array_filter($points, $inside));

        if (count($remaining) < 2) {
            return false;
        }

        $points = $remaining;

        foreach ($gpxFile->tracks as $track) {
            foreach ($track->segments as $segment) {
                $segment->points = array_values(array_filter($segment->points, $inside));
            }

            $track->segments = array_values(array_filter($track->segments, static fn (Segment $segment): bool => [] !== $segment->points));
        }

        $gpxFile->tracks = array_values(array_filter($gpxFile->tracks, static fn (Track $track): bool => [] !== $track->segments));

        return true;
    }

    private function isKnown(User $user, string $fileHash): bool
    {
        return $this->isPending($user, $fileHash) || $this->activityRepository->existsForFile($user, $fileHash);
    }

    /**
     * Dieselbe Datei zweimal, bevor der Aufrufer flusht: Die Datenbank kennt die erste noch
     * nicht, und beim Flush bräche der ganze Stapel an der Eindeutigkeit ab.
     */
    private function isPending(User $user, string $fileHash): bool
    {
        foreach ($this->entityManager->getUnitOfWork()->getScheduledEntityInsertions() as $entity) {
            if ($entity instanceof Activity && $entity->getFileHash() === $fileHash && $entity->getUser() === $user) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<Point> $points
     */
    private function encodePolyline(array $points): string
    {
        $coordinates = array_map(static fn (Point $point): array => [(float) $point->latitude, (float) $point->longitude], $points);

        $reduced = (new RadialDistance($coordinates))->reduce(PolylineResolution::MEDIUM->tolerance());

        return \Polyline::Encode(array_map(static fn (object $point): array => [$point->x, $point->y], $reduced));
    }
}
