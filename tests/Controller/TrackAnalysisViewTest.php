<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Criticalmass\Geo\GpxService\TrackPointSensors;
use App\Entity\Ride;
use App\Entity\Track;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use phpGPX\Models\GpxFile;
use phpGPX\Models\Point;
use phpGPX\Models\Segment;
use phpGPX\Models\Track as GpxTrack;

class TrackAnalysisViewTest extends AbstractControllerTestCase
{
    private const string OWNER = 'testuser@criticalmass.in';
    private const string OTHER = 'cyclist@criticalmass.in';

    public function testOwnerSeesAnalysisWithSensorData(): void
    {
        $client = static::createClient();
        [$track, $file] = $this->createTrack(withHeartRate: true);

        try {
            $this->loginAs($client, self::OWNER);
            $crawler = $client->request('GET', sprintf('/track/view/%d', $track->getId()));

            self::assertResponseIsSuccessful();
            $text = str_replace("\u{a0}", ' ', $crawler->filter('main, body')->first()->text());
            self::assertStringContainsString('Analyse', $text);
            self::assertStringContainsString('Herzfrequenz', $text);
            self::assertStringContainsString('Bestzeiten', $text);
            self::assertStringContainsString('20,0 km/h', $text);

            $series = json_decode((string) $crawler->filter('[data-controller="track-analysis"]')->attr('data-track-analysis-series-value'), true);
            self::assertArrayHasKey('heartRate', $series);
            self::assertArrayHasKey('speed', $series);
        } finally {
            $this->cleanUp($track, $file);
        }
    }

    public function testTrackWithoutSensorsShowsNoSensorTiles(): void
    {
        $client = static::createClient();
        [$track, $file] = $this->createTrack(withHeartRate: false);

        try {
            $this->loginAs($client, self::OWNER);
            $crawler = $client->request('GET', sprintf('/track/view/%d', $track->getId()));

            self::assertResponseIsSuccessful();
            self::assertStringContainsString('Bewegungszeit', $crawler->text());
            self::assertStringNotContainsString('Herzfrequenz', $crawler->text());
        } finally {
            $this->cleanUp($track, $file);
        }
    }

    public function testOtherUsersCannotSeeTheTrack(): void
    {
        $client = static::createClient();
        [$track, $file] = $this->createTrack(withHeartRate: true);

        try {
            $this->loginAs($client, self::OTHER);
            $client->request('GET', sprintf('/track/view/%d', $track->getId()));

            self::assertResponseStatusCodeSame(403);
        } finally {
            $this->cleanUp($track, $file);
        }
    }

    /**
     * @return array{Track, string}
     */
    private function createTrack(bool $withHeartRate): array
    {
        $points = [];

        // 6 km mit 20 km/h, ein Punkt je 10 s.
        for ($i = 0; $i <= 108; ++$i) {
            $point = new Point(Point::TRACKPOINT);
            $point->latitude = 53.55 + $i * 55.56 / 111195;
            $point->longitude = 9.99;
            $point->elevation = 10.0;
            $point->time = new \DateTime('@' . (1_790_000_000 + $i * 10));

            if ($withHeartRate) {
                TrackPointSensors::apply($point, heartRate: 150.0);
            }

            $points[] = $point;
        }

        $segment = new Segment();
        $segment->points = $points;
        $gpxTrack = new GpxTrack();
        $gpxTrack->segments[] = $segment;
        $gpxFile = new GpxFile();
        $gpxFile->tracks[] = $gpxTrack;

        $filename = sprintf('analysis-test-%s.gpx', bin2hex(random_bytes(6)));
        $directory = (string) static::getContainer()->getParameter('upload_destination.track');

        // In der CI gibt es das Upload-Verzeichnis nicht.
        if (!is_dir($directory)) {
            mkdir($directory, 0775, true);
        }

        $path = sprintf('%s/%s', $directory, $filename);
        self::assertNotFalse(file_put_contents($path, $gpxFile->toXML()->saveXML()));

        $em = $this->em();
        $owner = $em->getRepository(User::class)->findOneBy(['email' => self::OWNER]);
        $ride = $em->getRepository(Ride::class)->findOneBy([], ['id' => 'ASC']);
        self::assertInstanceOf(User::class, $owner);
        self::assertInstanceOf(Ride::class, $ride);

        $track = (new Track())
            ->setUser($owner)
            ->setUsername('testuser')
            ->setRide($ride)
            ->setSource(Track::TRACK_SOURCE_GPX)
            ->setReviewed(true);
        $track->setTrackFilename($filename);
        $track->setStartPoint(0);
        $track->setEndPoint(108);
        $track->setUpdatedAt(new \DateTime());
        $track->setDistance(6.0);

        $em->persist($track);
        $em->flush();

        return [$track, $path];
    }

    private function cleanUp(Track $track, string $file): void
    {
        @unlink($file);
        $em = $this->em();
        $em->find(Track::class, $track->getId())?->setEnabled(false);
        $em->flush();
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }
}
