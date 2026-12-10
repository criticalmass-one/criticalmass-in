<?php declare(strict_types=1);

namespace Tests\Command\Track;

use App\Criticalmass\Geo\GpxService\GpxServiceInterface;
use App\Entity\Track;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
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

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = static::getContainer()->get('doctrine')->getManager();

        $track = $this->entityManager->getRepository(Track::class)->findOneBy(['deleted' => false], ['id' => 'ASC']);
        self::assertNotNull($track);

        // Halb beschnitten: Bereich 10–80 von 100 Punkten, Strecke noch 30 km.
        $track
            ->setPoints(100)
            ->setStartPoint(10)
            ->setEndPoint(80)
            ->setDistance(30.0)
            ->setTrackFilename('halb-beschnitten.gpx');
        $this->entityManager->flush();

        $this->trackId = (int) $track->getId();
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
        $gpxService->method('generateLatLngList')->willThrowException(new \RuntimeException('GPX kaputt'));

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

    private function gpxService(float $rangeKilometers): GpxServiceInterface&MockObject
    {
        $gpxService = $this->createMock(GpxServiceInterface::class);
        $gpxService->method('calculateDistance')->willReturn($rangeKilometers);
        $gpxService->method('generatePolylineAtResolution')->willReturn(self::POLYLINE);
        $gpxService->method('getStartDateTime')->willReturn(new \DateTime('2026-12-04 17:45:00', new \DateTimeZone('UTC')));
        $gpxService->method('getEndDateTime')->willReturn(new \DateTime('2026-12-04 20:10:00', new \DateTimeZone('UTC')));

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

    private function storedDistance(): float
    {
        return (float) $this->entityManager->getConnection()->fetchOne('SELECT distance FROM track WHERE id = ?', [$this->trackId]);
    }
}
