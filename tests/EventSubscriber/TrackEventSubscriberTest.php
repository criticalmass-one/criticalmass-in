<?php declare(strict_types=1);

namespace Tests\EventSubscriber;

use App\Criticalmass\Geo\GpxService\GpxServiceInterface;
use App\Criticalmass\Participation\Manager\ParticipationManagerInterface;
use App\Criticalmass\Statistic\RideEstimateConverter\RideEstimateConverterInterface;
use App\Criticalmass\Statistic\RideEstimateHandler\RideEstimateHandler;
use App\Entity\Ride;
use App\Entity\RideEstimate;
use App\Entity\Track;
use App\Entity\TrackPolyline;
use App\Enum\PolylineResolution;
use App\Event\Track\TrackDeletedEvent;
use App\Event\Track\TrackHiddenEvent;
use App\Event\Track\TrackShownEvent;
use App\Event\Track\TrackTimeEvent;
use App\Event\Track\TrackTrimmedEvent;
use App\Event\Track\TrackUploadedEvent;
use App\EventSubscriber\TrackEventSubscriber;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use phpGPX\Models\GpxFile;
use phpGPX\Models\Point;

final class TrackEventSubscriberTest extends TestCase
{
    private MockObject&GpxServiceInterface $gpxService;
    private MockObject&ObjectManager $manager;
    private MockObject&RideEstimateHandler $estimateHandler;
    private MockObject&RideEstimateConverterInterface $estimateConverter;
    private MockObject&ParticipationManagerInterface $participationManager;
    private TrackEventSubscriber $subscriber;
    private Ride $ride;

    protected function setUp(): void
    {
        $this->ride = new Ride();

        $this->gpxService = $this->createMock(GpxServiceInterface::class);
        $this->manager = $this->createMock(ObjectManager::class);
        $this->estimateHandler = $this->createMock(RideEstimateHandler::class);
        $this->estimateHandler->method('setRide')->willReturnSelf();
        $this->estimateHandler->method('flushEstimates')->willReturnSelf();
        $this->estimateHandler->method('calculateEstimates')->willReturnSelf();
        $this->estimateConverter = $this->createMock(RideEstimateConverterInterface::class);
        $this->participationManager = $this->createMock(ParticipationManagerInterface::class);

        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($this->manager);

        $this->subscriber = new TrackEventSubscriber(
            $this->gpxService,
            $registry,
            $this->estimateHandler,
            $this->estimateConverter,
            $this->participationManager,
        );
    }

    #[Test]
    public function hidingATrackRemovesItsEstimateAndRecalculatesTheRide(): void
    {
        $estimate = new RideEstimate();
        $track = (new Track())->setRide($this->ride)->setRideEstimate($estimate);

        $this->manager->expects(self::once())->method('remove')->with($estimate);
        $this->manager->expects(self::atLeastOnce())->method('flush');
        $this->estimateHandler->expects(self::once())->method('setRide')->with($this->ride);
        $this->estimateHandler->expects(self::once())->method('flushEstimates');
        $this->estimateHandler->expects(self::once())->method('calculateEstimates');

        $this->subscriber->onTrackHidden(new TrackHiddenEvent($track));

        self::assertNull($track->getRideEstimate());
    }

    #[Test]
    public function deletingATrackWithoutEstimateDoesNotRemoveAnything(): void
    {
        $track = (new Track())->setRide($this->ride);

        $this->manager->expects(self::never())->method('remove');
        $this->estimateHandler->expects(self::once())->method('calculateEstimates');

        $this->subscriber->onTrackDeleted(new TrackDeletedEvent($track));
    }

    #[Test]
    public function showingATrackAddsAnEstimateFromIt(): void
    {
        $track = (new Track())->setRide($this->ride);

        $this->estimateConverter->expects(self::once())->method('addEstimateFromTrack')->with($track)->willReturnSelf();
        $this->estimateHandler->expects(self::once())->method('setRide')->with($this->ride);
        $this->estimateHandler->expects(self::never())->method('flushEstimates');
        $this->estimateHandler->expects(self::once())->method('calculateEstimates');

        $this->subscriber->onTrackShown(new TrackShownEvent($track));
    }

    #[Test]
    public function timeChangeUpdatesStartAndEndFromGpx(): void
    {
        $track = (new Track())->setRide($this->ride);
        $start = new \DateTime('2024-05-31 19:00:00');
        $end = new \DateTime('2024-05-31 21:00:00');

        // Die Datei wird einmal gelesen, nicht je Start und Ende.
        $this->gpxService->expects(self::once())->method('getPointsInRange')->with($track)->willReturn([self::point('2024-05-31 19:00:00'), self::point('2024-05-31 20:00:00'), self::point('2024-05-31 21:00:00')]);
        $this->gpxService->expects(self::never())->method('getStartDateTime');
        $this->gpxService->expects(self::never())->method('getEndDateTime');
        $this->manager->expects(self::once())->method('flush');

        $this->subscriber->onTrackTime(new TrackTimeEvent($track));

        self::assertEquals($start, $track->getStartDateTime());
        self::assertEquals($end, $track->getEndDateTime());
    }

    #[Test]
    public function timeChangeKeepsExistingValuesWhenGpxHasNone(): void
    {
        $start = new \DateTime('2024-05-31 19:00:00');
        $track = (new Track())->setRide($this->ride);
        $track->setStartDateTime($start);

        $this->gpxService->method('getPointsInRange')->willReturn([]);

        $this->subscriber->onTrackTime(new TrackTimeEvent($track));

        self::assertSame($start, $track->getStartDateTime());
        self::assertNull($track->getEndDateTime());
    }

    #[Test]
    public function trimmingUpdatesExistingPolylinesInsteadOfReplacingThem(): void
    {
        // Entfernen + neu Anlegen endete in Produktion im Unique-Key
        // (track_id, resolution): Doctrine fuehrt die INSERTs vor den DELETEs aus.
        $track = (new Track())->setRide($this->ride);
        $existing = [];

        foreach (PolylineResolution::cases() as $resolution) {
            $polyline = (new TrackPolyline())
                ->setResolution($resolution)
                ->setPolyline('_p~iF~ps|U')
                ->setNumPoints(1);
            $track->addTrackPolyline($polyline);
            $existing[$resolution->value] = $polyline;
        }

        $trimmed = '_p~iF~ps|U_ulLnnqC';
        $points = [self::point('2024-05-31T19:00:00Z'), self::point('2024-05-31T20:30:00Z')];

        // Die Datei wird einmal gelesen, nicht je Auflösung, Punktliste, Zeit und Länge.
        $this->gpxService->expects(self::once())->method('getPointsInRange')->with($track)->willReturn($points);
        $this->gpxService->expects(self::never())->method('loadFromTrack');
        $this->gpxService->method('generatePolylineFromPoints')->with($points)->willReturn($trimmed);
        $this->gpxService->method('generateLatLngListFromPoints')->with($points)->willReturn('');
        $this->gpxService->method('calculateDistanceFromPoints')->with($points)->willReturn(1.5);
        $this->estimateConverter->method('addEstimateFromTrack')->willReturnSelf();

        $this->subscriber->onTrackTrimmed(new TrackTrimmedEvent($track));

        self::assertSame(1.5, $track->getDistance());
        self::assertEquals(new \DateTime('2024-05-31T19:00:00Z'), $track->getStartDateTime());
        self::assertEquals(new \DateTime('2024-05-31T20:30:00Z'), $track->getEndDateTime());

        self::assertCount(count(PolylineResolution::cases()), $track->getTrackPolylines());

        foreach (PolylineResolution::cases() as $resolution) {
            $polyline = $track->getPolylineByResolution($resolution);

            self::assertSame($existing[$resolution->value], $polyline);
            self::assertSame($trimmed, $polyline->getPolyline());
            self::assertSame(2, $polyline->getNumPoints());
        }
    }

    #[Test]
    public function uploadReadsTheGpxFileOnlyOnce(): void
    {
        $user = $this->createMock(\App\Entity\User::class);
        $track = (new Track())->setRide($this->ride)->setUser($user);
        $points = [self::point('2024-05-31T19:00:00Z'), self::point('2024-05-31T20:30:00Z')];
        $gpxFile = self::gpxFile($points);

        $this->gpxService->expects(self::once())->method('loadFromTrack')->with($track)->willReturn($gpxFile);
        $this->gpxService->expects(self::once())->method('getPointsFromGpxFile')->with($gpxFile)->willReturn($points);
        $this->gpxService->expects(self::never())->method('getPointsInRange');
        $this->gpxService->expects(self::never())->method('getPoints');
        $this->gpxService->expects(self::exactly(count(PolylineResolution::cases())))->method('generatePolylineFromPoints')->with($points)->willReturn('_p~iF~ps|U');
        $this->gpxService->expects(self::once())->method('generateLatLngListFromPoints')->with($points)->willReturn('[]');
        $this->estimateConverter->method('addEstimateFromTrack')->willReturnSelf();

        $this->subscriber->onTrackUploaded(new TrackUploadedEvent($track));

        self::assertSame(2, $track->getPoints());
        self::assertSame(0, $track->getStartPoint());
        self::assertSame(1, $track->getEndPoint());
        self::assertCount(count(PolylineResolution::cases()), $track->getTrackPolylines());
    }

    #[Test]
    #[TestWith([true, 1])]
    #[TestWith([false, 0])]
    public function uploadConfirmsParticipationOnlyForEnabledRides(bool $enabled, int $expectedParticipations): void
    {
        $this->ride->setEnabled($enabled);
        $track = (new Track())->setRide($this->ride)->setUser(new \App\Entity\User());

        $points = [self::point('2024-05-31T19:00:00Z'), self::point('2024-05-31T20:30:00Z')];
        $this->gpxService->method('loadFromTrack')->willReturn(self::gpxFile($points));
        $this->gpxService->method('getPointsFromGpxFile')->willReturn($points);
        $this->gpxService->method('generatePolylineFromPoints')->willReturn('_p~iF~ps|U');
        $this->gpxService->method('generateLatLngListFromPoints')->willReturn('[]');
        $this->estimateConverter->method('addEstimateFromTrack')->willReturnSelf();
        $this->participationManager->expects(self::exactly($expectedParticipations))->method('participate')->with($this->ride, 'yes');

        $this->subscriber->onTrackUploaded(new TrackUploadedEvent($track));

        self::assertSame(2, $track->getPoints());
    }

    /** @param Point[] $points */
    private static function gpxFile(array $points): GpxFile
    {
        $segment = new \phpGPX\Models\Segment();
        $segment->points = $points;
        $gpxTrack = new \phpGPX\Models\Track();
        $gpxTrack->segments[] = $segment;
        $gpxTrack->recalculateStats();
        $gpxFile = new GpxFile();
        $gpxFile->tracks[] = $gpxTrack;

        return $gpxFile;
    }

    private static function point(string $time): Point
    {
        $point = new Point(Point::TRACKPOINT);
        $point->latitude = 53.55;
        $point->longitude = 9.99;
        $point->time = new \DateTime($time);

        return $point;
    }

    #[Test]
    public function subscribesToAllTrackEvents(): void
    {
        $events = TrackEventSubscriber::getSubscribedEvents();

        self::assertSame([
            'track.deleted', 'track.hidden', 'track.shown', 'track.time', 'track.trimmed', 'track.updated', 'track.uploaded',
        ], array_keys($events));
    }
}
