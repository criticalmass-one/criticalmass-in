<?php declare(strict_types=1);

namespace App\Criticalmass\Activity;

use App\Criticalmass\Activity\Power\PowerCurveCalculator;
use App\Criticalmass\Activity\Sensor\SensorAnalyzer;
use App\Criticalmass\Activity\Sensor\SensorRecordingCodec;
use App\Criticalmass\Geo\TrackFile\NoGpsPointsException;
use App\Criticalmass\Geo\TrackFile\TrackFileNormalizer;
use App\Criticalmass\MassTrackImport\Matching\GpxTrackReader;
use App\Criticalmass\MassTrackImport\UploadedTrackCandidate\TrackFileFormat;
use App\Criticalmass\TrackAnalysis\TrackAnalysis;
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
                $analysis = $this->analyzer->analyze($points);
                $part = $this->part($points, $analysis, $metadata, $this->analyzer->analyze(...));
            } catch (NoGpsPointsException) {
                $hasPosition = false;
                $gpxFile = $this->normalizer->loadSensorFile($filePath, $originalName);
                $points = array_values($gpxFile->tracks[0]->segments[0]->points);
                $analysis = $this->sensorAnalyzer->analyze($points);
                $part = $this->part($points, $analysis, $metadata, $this->sensorAnalyzer->analyze(...));
            }
        } catch (\Throwable $exception) {
            return ActivityImportResult::rejected('Datei nicht lesbar: ' . mb_substr($exception->getMessage(), 0, 120));
        }

        if (null === $analysis) {
            return ActivityImportResult::rejected('keine Messpunkte mit Zeit');
        }

        if (null !== $metadata->window) {
            if (null !== $part) {
                [$points, $analysis] = $part;
                $this->cut($gpxFile, $metadata->window);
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
     * Der Ausschnitt im Zeitfenster samt Auswertung, oder null, wenn die ganze Datei zählt.
     *
     * Beginn und Dauer aus der Quelle allein genügen nicht: Bei alten Aufzeichnungen passen sie
     * nicht zur Datei, obwohl diese vollständig zur Aktivität gehört. Nennt die Quelle eine
     * Strecke, entscheidet deshalb, was ihr näher kommt.
     *
     * @param list<Point>                              $points  der Zeit nach sortiert
     * @param callable(list<Point>): (?TrackAnalysis) $analyze
     *
     * @return array{non-empty-list<Point>, TrackAnalysis}|null
     */
    private function part(array $points, ?TrackAnalysis $whole, ActivityMetadata $metadata, callable $analyze): ?array
    {
        $window = $metadata->window;

        if (null === $window || null === $whole || [] === $points || !$window->cuts($points[0]->time->getTimestamp(), $points[count($points) - 1]->time->getTimestamp())) {
            return null;
        }

        $inside = array_values(array_filter($points, static fn (Point $point): bool => $window->contains($point->time->getTimestamp())));
        $analysis = $analyze($inside);

        if ([] === $inside || null === $analysis) {
            return null;
        }

        $expected = $metadata->numbers->distance;

        if (null !== $expected && abs($whole->distanceKm - $expected) < abs($analysis->distanceKm - $expected)) {
            return null;
        }

        return [$inside, $analysis];
    }

    /**
     * Nimmt alles außerhalb des Zeitfensters aus der Datei, bevor sie abgelegt wird.
     */
    private function cut(GpxFile $gpxFile, TimeWindow $window): void
    {
        $inside = static fn (Point $point): bool => $point->time instanceof \DateTimeInterface && $window->contains($point->time->getTimestamp());

        foreach ($gpxFile->tracks as $track) {
            foreach ($track->segments as $segment) {
                $segment->points = array_values(array_filter($segment->points, $inside));
            }

            $track->segments = array_values(array_filter($track->segments, static fn (Segment $segment): bool => [] !== $segment->points));
        }

        $gpxFile->tracks = array_values(array_filter($gpxFile->tracks, static fn (Track $track): bool => [] !== $track->segments));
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
