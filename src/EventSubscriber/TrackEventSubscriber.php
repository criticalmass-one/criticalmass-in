<?php declare(strict_types=1);

namespace App\EventSubscriber;

use App\Criticalmass\Geo\GpxService\GpxServiceInterface;
use App\Criticalmass\Participation\Manager\ParticipationManagerInterface;
use App\Criticalmass\Statistic\RideEstimateConverter\RideEstimateConverterInterface;
use App\Criticalmass\Statistic\RideEstimateHandler\RideEstimateHandler;
use App\Criticalmass\Statistic\RideEstimateHandler\RideEstimateHandlerInterface;
use App\Entity\Ride;
use App\Entity\Track;
use App\Entity\TrackPolyline;
use App\Enum\PolylineResolution;
use App\Event\Track\TrackDeletedEvent;
use App\Event\Track\TrackHiddenEvent;
use App\Event\Track\TrackShownEvent;
use App\Event\Track\TrackTimeEvent;
use App\Event\Track\TrackTrimmedEvent;
use App\Event\Track\TrackUpdatedEvent;
use App\Event\Track\TrackUploadedEvent;
use Doctrine\Persistence\ManagerRegistry;
use phpGPX\Models\GpxFile;
use phpGPX\Models\Point;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

class TrackEventSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly GpxServiceInterface $gpxService,
        private readonly ManagerRegistry $registry,
        private readonly RideEstimateHandler $rideEstimateHandler,
        private readonly RideEstimateConverterInterface $rideEstimateConverter,
        private readonly ParticipationManagerInterface $participationManager,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            TrackDeletedEvent::NAME => 'onTrackDeleted',
            TrackHiddenEvent::NAME => 'onTrackHidden',
            TrackShownEvent::NAME => 'onTrackShown',
            TrackTimeEvent::NAME => 'onTrackTime',
            TrackTrimmedEvent::NAME => 'onTrackTrimmed',
            TrackUpdatedEvent::NAME => 'onTrackUpdated',
            TrackUploadedEvent::NAME => 'onTrackUploaded',
        ];
    }

    public function onTrackHidden(TrackHiddenEvent $trackHiddenEvent): void
    {
        $track = $trackHiddenEvent->getTrack();
        $this->removeEstimateFromTrack($track);

        $this->rideEstimateHandler
            ->setRide($track->getRide())
            ->flushEstimates()
            ->calculateEstimates();
    }

    public function onTrackShown(TrackShownEvent $trackShownEvent): void
    {
        $track = $trackShownEvent->getTrack();
        $ride = $track->getRide();

        $this->addRideEstimate($track, $ride);
    }

    public function onTrackDeleted(TrackDeletedEvent $trackDeletedEvent): void
    {
        $track = $trackDeletedEvent->getTrack();
        $this->removeEstimateFromTrack($track);

        $this->rideEstimateHandler
            ->setRide($track->getRide())
            ->flushEstimates()
            ->calculateEstimates();
    }

    public function onTrackTime(TrackTimeEvent $trackTimeEvent): void
    {
        $track = $trackTimeEvent->getTrack();

        $this->updateTrackProperties($track);

        $this->registry->getManager()->flush();
    }

    public function onTrackUploaded(TrackUploadedEvent $trackUploadedEvent): void
    {
        $track = $trackUploadedEvent->getTrack();

        // Die Datei wird einmal gelesen; Polylinien und Punktliste rechnen mit denselben
        // Punkten. Nach dem Upload umfasst der Bereich alle Punkte.
        $gpxFile = $this->gpxService->loadFromTrack($track);
        $points = $this->gpxService->getPointsFromGpxFile($gpxFile);

        $this->loadTrackProperties($track, $gpxFile, count($points));
        $this->addRideEstimate($track, $track->getRide());
        $this->updateLatLngList($track, $points);
        $this->updatePolyline($track, $points);

        $this->registry->getManager()->flush();

        $this->participationManager->participate($track->getRide(), 'yes');
    }

    public function onTrackTrimmed(TrackTrimmedEvent $trackTrimmedEvent): void
    {
        $track = $trackTrimmedEvent->getTrack();

        $this->removeEstimateFromTrack($track);

        // Einmal lesen statt je Auflösung, Punktliste, Zeit und Länge erneut.
        $points = $this->gpxService->getPointsInRange($track);

        $this->updatePolyline($track, $points);

        $this->updateLatLngList($track, $points);

        $this->updateTrackPropertiesFromPoints($track, $points);

        $track->setDistance($this->gpxService->calculateDistanceFromPoints($points));

        $this->updateEstimates($track);

        $this->registry->getManager()->flush();
    }

    protected function addRideEstimate(Track $track, Ride $ride): void
    {
        $this->rideEstimateConverter->addEstimateFromTrack($track);

        $this->rideEstimateHandler
            ->setRide($ride)
            ->calculateEstimates();
    }

    /**
     * @param Point[] $points die Punkte im Bereich des Tracks
     */
    protected function updatePolyline(Track $track, array $points): void
    {
        foreach (PolylineResolution::cases() as $resolution) {
            $polylineString = $this->gpxService->generatePolylineFromPoints($points, $resolution);
            $numPoints = (int) (count(\Polyline::Decode($polylineString)) / 2);

            // Vorhandene Zeile ueberschreiben statt ersetzen: Doctrine fuehrt beim
            // Flush die INSERTs vor den DELETEs aus, eine neue Zeile kollidierte
            // also mit der alten am Unique-Key (track_id, resolution) — so endete
            // jedes Beschneiden eines Tracks in einem 500er.
            $trackPolyline = $track->getPolylineByResolution($resolution);

            if (!$trackPolyline) {
                $trackPolyline = (new TrackPolyline())->setResolution($resolution);
                $track->addTrackPolyline($trackPolyline);
            }

            $trackPolyline
                ->setPolyline($polylineString)
                ->setNumPoints($numPoints);
        }
    }

    /**
     * @param Point[] $points die Punkte im Bereich des Tracks
     */
    protected function updateLatLngList(Track $track, array $points): void
    {
        $track->setLatLngList($this->gpxService->generateLatLngListFromPoints($points));
    }

    protected function loadTrackProperties(Track $track, GpxFile $gpxFile, int $pointCounter): void
    {
        $totalDistance = 0.0;
        $startedAt = null;
        $finishedAt = null;

        foreach ($gpxFile->tracks as $gpxTrack) {
            $gpxStats = $gpxTrack->stats;

            if (null === $gpxStats) {
                continue;
            }

            if ($gpxStats->distance) {
                $totalDistance += $gpxStats->distance;
            }

            // Ein <trk> ohne Zeitstempel darf weder Start noch Ende verdrängen.
            if (null !== $gpxStats->startedAt && (null === $startedAt || $gpxStats->startedAt < $startedAt)) {
                $startedAt = $gpxStats->startedAt;
            }

            if (null !== $gpxStats->finishedAt && (null === $finishedAt || $gpxStats->finishedAt > $finishedAt)) {
                $finishedAt = $gpxStats->finishedAt;
            }
        }

        $track
            ->setPoints($pointCounter)
            ->setStartPoint(0)
            ->setEndPoint($pointCounter - 1)
            ->setStartDateTime($startedAt)
            ->setEndDateTime($finishedAt)
            ->setDistance($totalDistance / 1000) // phpGPX returns meters, we store kilometers
        ;
    }

    /**
     * @param Point[] $points
     */
    protected function updateTrackPropertiesFromPoints(Track $track, array $points): void
    {
        $first = reset($points);
        $last = end($points);

        if (false !== $first && $first->time) {
            $track->setStartDateTime(\DateTime::createFromInterface($first->time));
        }

        if (false !== $last && $last->time) {
            $track->setEndDateTime(\DateTime::createFromInterface($last->time));
        }
    }

    protected function updateTrackProperties(Track $track): void
    {
        $startDateTime = $this->gpxService->getStartDateTime($track);
        $endDateTime = $this->gpxService->getEndDateTime($track);

        if ($startDateTime) {
            $track->setStartDateTime($startDateTime);
        }

        if ($endDateTime) {
            $track->setEndDateTime($endDateTime);
        }
    }

    public function updateEstimates(Track $track): void
    {
        $this->rideEstimateConverter->addEstimateFromTrack($track);

        $this->rideEstimateHandler
            ->setRide($track->getRide())
            ->calculateEstimates();
    }

    protected function removeEstimateFromTrack(Track $track): void
    {
        $estimate = $track->getRideEstimate();

        $track->setRideEstimate(null);

        if ($estimate) {
            $this->registry->getManager()->remove($estimate);
        }

        $this->registry->getManager()->flush();
    }
}
