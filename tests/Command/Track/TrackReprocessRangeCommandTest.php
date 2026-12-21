<?php declare(strict_types=1);

namespace Tests\Command\Track;

use App\Criticalmass\Geo\GpxService\GpxServiceInterface;
use App\Entity\Track;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use phpGPX\Models\Point;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Tracks, deren Beschneiden auf halbem Weg scheiterte: Bereich gespeichert,
 * Strecke und Zeiten noch vom ganzen Track. Der Befehl findet und repariert
 * sie, und ein Fehler unterwegs darf nichts halb gespeichert zuruecklassen.
 */
class TrackReprocessRangeCommandTest extends KernelTestCase
{
    private const string POLYLINE = '_p~iF~ps|U_ulLnnqC_mqNvxq`@';

    private EntityManagerInterface $entityManager;
    private int $trackId;
    private int $rideId;
    private string $gpxFile;

    /** @var array<string, mixed> */
    private array $rideEstimates;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = static::getContainer()->get('doctrine')->getManager();

        // Ein eigener Track statt eines Fixture-Tracks: Die Test-DB wird
        // zwischen den Tests nicht zurueckgesetzt, und andere Tests lesen die
        // Fixture-Tracks samt ihren GPX-Dateien.
        $fixture = $this->entityManager->getRepository(Track::class)->findOneBy(['deleted' => false], ['id' => 'ASC']);
        self::assertNotNull($fixture);

        $ride = $fixture->getRide();
        $this->rideId = (int) $ride->getId();
        $this->rideEstimates = $this->entityManager->getConnection()->fetchAssociative(
            'SELECT estimatedparticipants, estimateddistance, estimatedduration FROM ride WHERE id = ?',
            [$this->rideId],
        );

        // Halb beschnitten: Bereich 10–80 von 100 Punkten, Strecke noch 30 km.
        // Einzeln gesetzt: Die Setter der Geo-Basisklasse geben deren Typ zurueck.
        $track = new Track();
        $track->setRide($ride);
        $track->setUser($fixture->getUser());
        $track->setUsername('reprocess-test');
        $track->setSource(Track::TRACK_SOURCE_GPX);
        $track->setStartPoint(10);
        $track->setEndPoint(80);
        $track->setEnabled(true);
        $track->setDeleted(false);
        $track->setReviewed(true);
        $track->setTrackFilename('reprocess-test.gpx');
        $track->setPoints(100);
        $track->setDistance(30.0);
        $track->setStartDateTime(new \DateTime('2026-12-04 17:00:00', new \DateTimeZone('UTC')));
        $track->setEndDateTime(new \DateTime('2026-12-04 22:54:00', new \DateTimeZone('UTC')));
        $track->setCreationDateTime(new \DateTime());

        $this->entityManager->persist($track);
        $this->entityManager->flush();

        $this->trackId = (int) $track->getId();

        // Der Befehl ueberspringt Tracks ohne Datei; der Inhalt ist egal, gelesen
        // wird ueber den gestubbten GpxService.
        $this->gpxFile = sprintf('%s/reprocess-test.gpx', static::getContainer()->getParameter('upload_destination.track'));
        @mkdir(dirname($this->gpxFile), 0777, true);
        file_put_contents($this->gpxFile, '<gpx/>');
    }

    protected function tearDown(): void
    {
        @unlink($this->gpxFile);

        $connection = static::getContainer()->get('doctrine')->getConnection();
        $connection->executeStatement('DELETE FROM ride_estimate WHERE track_id = ?', [$this->trackId]);
        $connection->executeStatement('DELETE FROM track_polyline WHERE track_id = ?', [$this->trackId]);
        $connection->executeStatement('DELETE FROM track WHERE id = ?', [$this->trackId]);
        $connection->executeStatement(
            'UPDATE ride SET estimatedparticipants = ?, estimateddistance = ?, estimatedduration = ? WHERE id = ?',
            [$this->rideEstimates['estimatedparticipants'], $this->rideEstimates['estimateddistance'], $this->rideEstimates['estimatedduration'], $this->rideId],
        );

        parent::tearDown();
    }

    public function testDryRunFindsStaleTrackAndChangesNothing(): void
    {
        $this->gpxService(19.7);

        $tester = $this->reprocess(['--stale' => true, '--dry-run' => true]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString((string) $this->trackId, $tester->getDisplay());
        self::assertStringContainsString('would be reprocessed', $tester->getDisplay());
        self::assertEqualsWithDelta(30.0, $this->storedDistance(), 0.001);
    }

    public function testTrackMatchingItsRangeIsNotStale(): void
    {
        $this->gpxService(30.0);

        $tester = $this->reprocess(['--stale' => true, '--dry-run' => true]);

        self::assertStringNotContainsString('would be reprocessed', $tester->getDisplay());
    }

    public function testReprocessUpdatesDistanceAndTimes(): void
    {
        $this->gpxService(19.7);

        $tester = $this->reprocess(['ids' => [(string) $this->trackId]]);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertEqualsWithDelta(19.7, $this->storedDistance(), 0.001);

        $times = $this->entityManager->getConnection()->fetchAssociative('SELECT startdatetime, enddatetime FROM track WHERE id = ?', [$this->trackId]);
        self::assertStringStartsWith('2026-12-04 17:45', (string) $times['startdatetime']);
        self::assertStringStartsWith('2026-12-04 20:10', (string) $times['enddatetime']);
    }

    public function testFailureLeavesNothingHalfSaved(): void
    {
        $gpxService = $this->gpxService(19.7);
        $gpxService->method('generateLatLngListFromPoints')->willThrowException(new \RuntimeException('GPX kaputt'));

        // Wie im Browser: Das Formular hat den neuen Bereich nur in die Entity
        // geschrieben. Ohne Transaktion speicherte ihn der Zwischen-Flush des
        // Subscribers, bevor der spaetere Schritt scheiterte.
        $this->entityManager->find(Track::class, $this->trackId)->setStartPoint(20);

        try {
            $this->reprocess(['ids' => [(string) $this->trackId]]);
            self::fail('Exception expected');
        } catch (\RuntimeException $exception) {
            self::assertSame('GPX kaputt', $exception->getMessage());
        }

        self::assertEqualsWithDelta(30.0, $this->storedDistance(), 0.001);
        self::assertSame(10, (int) $this->entityManager->getConnection()->fetchOne('SELECT startpoint FROM track WHERE id = ?', [$this->trackId]));
    }

    public function testTrackWithoutFileIsSkippedInsteadOfZeroed(): void
    {
        unlink($this->gpxFile);
        $this->gpxService(0.0);

        $tester = $this->reprocess(['--stale' => true]);

        self::assertStringContainsString('Nothing to do', $tester->getDisplay());
        self::assertEqualsWithDelta(30.0, $this->storedDistance(), 0.001);

        $tester = $this->reprocess(['ids' => [(string) $this->trackId]]);

        self::assertStringContainsString('missing', $tester->getDisplay());
        self::assertEqualsWithDelta(30.0, $this->storedDistance(), 0.001);
    }

    private function gpxService(float $rangeKilometers): GpxServiceInterface&MockObject
    {
        $gpxService = $this->createMock(GpxServiceInterface::class);
        // Nur der eigene Track ist halb beschnitten; alle anderen passen zu
        // ihrer gespeicherten Strecke und duerfen nicht als veraltet gelten.
        $trackId = $this->trackId;
        $gpxService->method('calculateDistance')->willReturnCallback(
            static fn (Track $track): float => $track->getId() === $trackId ? $rangeKilometers : (float) $track->getDistance(),
        );
        $gpxService->method('generatePolylineAtResolution')->willReturn(self::POLYLINE);
        $gpxService->method('getStartDateTime')->willReturn(new \DateTime('2026-12-04 17:45:00', new \DateTimeZone('UTC')));
        $gpxService->method('getEndDateTime')->willReturn(new \DateTime('2026-12-04 20:10:00', new \DateTimeZone('UTC')));

        // Der Subscriber liest die Punkte beim Beschneiden einmal und rechnet mit ihnen weiter.
        $gpxService->method('getPointsInRange')->willReturn([
            self::point('2026-12-04 17:45:00'),
            self::point('2026-12-04 20:10:00'),
        ]);
        $gpxService->method('calculateDistanceFromPoints')->willReturn($rangeKilometers);
        $gpxService->method('generatePolylineFromPoints')->willReturn(self::POLYLINE);

        static::getContainer()->set(GpxServiceInterface::class, $gpxService);

        return $gpxService;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function reprocess(array $input): CommandTester
    {
        $application = new Application(self::$kernel);
        $application->setCatchExceptions(false);
        $tester = new CommandTester($application->find('criticalmass:track:reprocess-range'));
        $tester->execute($input);

        return $tester;
    }

    private static function point(string $time): Point
    {
        $point = new Point(Point::TRACKPOINT);
        $point->latitude = 53.55;
        $point->longitude = 9.99;
        $point->time = new \DateTime($time, new \DateTimeZone('UTC'));

        return $point;
    }

    private function storedDistance(): float
    {
        return (float) $this->entityManager->getConnection()->fetchOne('SELECT distance FROM track WHERE id = ?', [$this->trackId]);
    }
}
