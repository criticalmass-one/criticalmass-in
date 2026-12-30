<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Criticalmass\Geo\GpxService\GpxServiceInterface;
use App\Entity\Photo;
use App\Entity\Track;
use App\Event\Track\TrackDeletedEvent;
use App\Event\Track\TrackHiddenEvent;
use App\Event\Track\TrackTrimmedEvent;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Fotopositionen, die aus einem Track stammen, verschwinden mit dem Teil des Tracks,
 * den sein Besitzer zurueckzieht. Andere Orte bleiben.
 *
 * Alles laeuft in einer Transaktion, die am Ende zurueckgerollt wird.
 */
final class TrackPhotoPositionTest extends KernelTestCase
{
    private EntityManagerInterface $manager;
    private Track $track;
    private string $file;

    /** @var list<string> */
    private array $copies = [];

    /** @var list<array{float, float}> */
    private array $points = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->manager = self::getContainer()->get('doctrine')->getManager();
        $this->manager->getConnection()->beginTransaction();

        $directory = (string) self::getContainer()->getParameter('upload_destination.track');

        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        $name = sprintf('photo-position-%s.gpx', bin2hex(random_bytes(6)));
        $this->file = $directory . '/' . $name;
        copy(\dirname(__DIR__) . '/PhotoGps/data/braunschweig.gpx', $this->file);

        $template = $this->photo('hamburg_ride_001.jpg');
        $this->track = new Track();
        $this->track->setUser($template->getUser());
        $this->track->setRide($template->getRide());
        $this->track->setCreationDateTime(new \DateTime());
        $this->track->setSource(Track::TRACK_SOURCE_GPX);
        $this->track->setTrackFilename($name);

        foreach (self::getContainer()->get(GpxServiceInterface::class)->getPoints($this->track) as $point) {
            $this->points[] = [(float) $point->latitude, (float) $point->longitude];
        }

        $this->track->setPoints(\count($this->points));
        $this->track->setStartPoint(0);
        $this->track->setEndPoint(\count($this->points) - 1);
        $this->manager->persist($this->track);
        $this->manager->flush();
    }

    protected function tearDown(): void
    {
        $this->manager->getConnection()->rollBack();
        @unlink($this->file);
        array_map(unlink(...), $this->copies);

        parent::tearDown();
    }

    public function testTrimmingWithdrawsOnlyPositionsFromTheCutOffPart(): void
    {
        $cutOff = $this->placedPhoto($this->points[0]);
        $kept = $this->placedPhoto($this->points[50]);
        $elsewhere = $this->placedPhoto([$this->points[0][0] + 0.0003, $this->points[0][1]]);

        $this->track->setStartPoint(20);
        self::getContainer()->get('event_dispatcher')->dispatch(new TrackTrimmedEvent($this->track), TrackTrimmedEvent::NAME);

        self::assertNull($this->position($cutOff));
        self::assertNotNull($this->position($kept));
        self::assertNotNull($this->position($elsewhere), 'Von Hand gesetzt oder aus der Kamera.');
    }

    /** @return iterable<string, array{class-string, string}> */
    public static function withdrawals(): iterable
    {
        yield 'hidden' => [TrackHiddenEvent::class, TrackHiddenEvent::NAME];
        yield 'deleted' => [TrackDeletedEvent::class, TrackDeletedEvent::NAME];
    }

    #[DataProvider('withdrawals')]
    public function testHidingOrDeletingWithdrawsEveryPositionOfTheTrack(string $event, string $name): void
    {
        $derived = $this->placedPhoto($this->points[50]);
        $elsewhere = $this->placedPhoto([$this->points[50][0] + 0.0003, $this->points[50][1]]);

        TrackHiddenEvent::class === $event ? $this->track->setEnabled(false) : $this->track->setDeleted(true);
        $this->manager->flush();
        self::getContainer()->get('event_dispatcher')->dispatch(new $event($this->track), $name);

        self::assertNull($this->position($derived));
        self::assertNotNull($this->position($elsewhere));
    }

    public function testAPlaceAnotherVisibleTrackStillShowsIsKept(): void
    {
        $photo = $this->placedPhoto($this->points[50]);
        $second = clone $this->track;
        (new \ReflectionProperty(Track::class, 'id'))->setValue($second, null);
        $this->manager->persist($second);

        $this->track->setDeleted(true);
        $this->manager->flush();
        self::getContainer()->get('event_dispatcher')->dispatch(new TrackDeletedEvent($this->track), TrackDeletedEvent::NAME);

        self::assertNotNull($this->position($photo));
    }

    /** Eine eigene Datei ersetzt den Track derselben Fahrt; ihre Punkte liegen Meter daneben. */
    public function testThePhotoFollowsToTheNearestPointOfAReplacingTrack(): void
    {
        $photo = $this->placedPhoto($this->points[50]);
        $second = $this->shiftedCopy();

        $this->track->setEnabled(false);
        $this->manager->flush();
        self::getContainer()->get('event_dispatcher')->dispatch(new TrackHiddenEvent($this->track), TrackHiddenEvent::NAME);

        $moved = $this->position($photo);
        self::assertNotNull($moved);
        self::assertNotSame($this->points[50][0] . ',' . $this->points[50][1], $moved);

        // Danach gehoert die Stelle zum neuen Track und faellt mit ihm weg.
        $second->setEnabled(false);
        $this->manager->flush();
        self::getContainer()->get('event_dispatcher')->dispatch(new TrackHiddenEvent($second), TrackHiddenEvent::NAME);
        self::assertNull($this->position($photo));
    }

    public function testTheWrittenPlaceGoesWithThePosition(): void
    {
        $photo = $this->placedPhoto($this->points[50]);
        $this->manager->find(Photo::class, $photo)?->setLocation('Musterstraße');
        $this->track->setEnabled(false);
        $this->manager->flush();
        self::getContainer()->get('event_dispatcher')->dispatch(new TrackHiddenEvent($this->track), TrackHiddenEvent::NAME);

        self::assertNull($this->position($photo));
        self::assertNull($this->manager->getConnection()->fetchOne('SELECT location FROM photo WHERE id = ?', [$photo]));
    }

    public function testATrackWithoutItsFileCanStillBeDeleted(): void
    {
        $photo = $this->placedPhoto($this->points[50]);
        unlink($this->file);

        $this->track->setDeleted(true);
        $this->manager->flush();
        self::getContainer()->get('event_dispatcher')->dispatch(new TrackDeletedEvent($this->track), TrackDeletedEvent::NAME);

        self::assertNotNull($this->position($photo));
    }

    public function testTheCommandCatchesUpOnTracksWithdrawnEarlier(): void
    {
        $photo = $this->placedPhoto($this->points[0]);
        $this->track->setStartPoint(20);
        $this->manager->flush();

        $tester = new CommandTester((new Application(self::$kernel))->find('criticalmass:photos:withdraw-track-positions'));

        $tester->execute(['--dry-run' => true]);
        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString((string) $photo, $tester->getDisplay());
        self::assertStringNotContainsString((string) $this->points[0][0], $tester->getDisplay());
        self::assertNotNull($this->position($photo));

        $tester->execute([]);
        $tester->assertCommandIsSuccessful();
        self::assertNull($this->position($photo));
    }

    private function shiftedCopy(): Track
    {
        $name = 'shifted-' . basename($this->file);
        $this->copies[] = $file = \dirname($this->file) . '/' . $name;
        file_put_contents($file, preg_replace_callback(
            '/lat="([0-9.]+)"/',
            static fn (array $match): string => sprintf('lat="%.7F"', (float) $match[1] + 0.00003),
            (string) file_get_contents($this->file),
        ));

        $copy = clone $this->track;
        (new \ReflectionProperty(Track::class, 'id'))->setValue($copy, null);
        $copy->setTrackFilename($name);
        $this->manager->persist($copy);
        $this->manager->flush();

        return $copy;
    }

    /** @param array{float, float} $point */
    private function placedPhoto(array $point): int
    {
        $template = $this->photo('hamburg_ride_001.jpg');
        $photo = (new Photo())
            ->setUser($template->getUser())
            ->setRide($template->getRide())
            ->setCity($template->getCity());
        $photo->setImageName(sprintf('position-%s.jpg', bin2hex(random_bytes(6))));
        $photo->setLatitude($point[0]);
        $photo->setLongitude($point[1]);
        $this->manager->persist($photo);
        $this->manager->flush();

        return (int) $photo->getId();
    }

    private function photo(string $imageName): Photo
    {
        $photo = $this->manager->getRepository(Photo::class)->findOneBy(['imageName' => $imageName]);
        self::assertInstanceOf(Photo::class, $photo);

        return $photo;
    }

    private function position(int $photoId): ?string
    {
        $row = $this->manager->getConnection()->fetchAssociative('SELECT latitude, longitude, coordinates FROM photo WHERE id = ?', [$photoId]);
        self::assertIsArray($row);
        self::assertSame(null === $row['latitude'], null === $row['longitude']);
        self::assertSame(null === $row['latitude'], null === $row['coordinates']);

        return null === $row['latitude'] ? null : $row['latitude'] . ',' . $row['longitude'];
    }
}
