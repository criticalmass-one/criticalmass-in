<?php declare(strict_types=1);

namespace Tests\Command\Upload;

use App\Entity\Photo;
use App\Entity\Ride;
use App\Entity\Track;
use App\Entity\TrackPolyline;
use App\Entity\User;
use App\Enum\PolylineResolution;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/** Laeuft in einer Transaktion, die danach zurueckgenommen wird. */
final class PurgeRemovedContentCommandTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private FilesystemOperator $tracks;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->connection->beginTransaction();
        $this->tracks = self::getContainer()->get('oneup_flysystem.flysystem_track_track_filesystem');
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();

        foreach ($this->files as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    public function testADeletedTrackLosesFileAndRouteAfterFourWeeks(): void
    {
        $id = $this->track('purge-test.gpx', deleted: true, removedDaysAgo: 29);

        $indexKey = $this->rememberPointIndex($id, 'purge-test.gpx');

        // Der Probelauf zaehlt nur.
        $dryRun = $this->execute(['--dry-run' => true]);
        self::assertStringContainsString((string) $id, $dryRun->getDisplay());
        self::assertTrue($this->tracks->fileExists('purge-test.gpx'));

        self::assertSame(Command::SUCCESS, $this->execute()->getStatusCode());

        self::assertFalse($this->tracks->fileExists('purge-test.gpx'));
        self::assertFalse(self::getContainer()->get('cache.app')->hasItem($indexKey));
        $track = $this->find(Track::class, $id);
        self::assertTrue($track->isPurged());
        self::assertTrue($track->getDeleted());
        self::assertNull($track->getTrackFilename());
        self::assertNull($track->getPolylineByResolution(PolylineResolution::COARSE));
        self::assertSame(20.0, $track->getDistance());

        // Zweiter Lauf: nichts mehr zu tun.
        self::assertStringContainsString('Purged 0 item(s)', $this->execute()->getDisplay());
    }

    public function testTheFourWeeksAreNotOverYet(): void
    {
        $id = $this->track('purge-test.gpx', deleted: true, removedDaysAgo: 27);

        $this->execute();

        self::assertTrue($this->tracks->fileExists('purge-test.gpx'));
        self::assertFalse($this->find(Track::class, $id)->isPurged());
    }

    /** Nur Geloeschtes ist betroffen, selbst wenn an Ausgeblendetem ein Zeitpunkt steht. */
    #[TestWith([null])]
    #[TestWith([100])]
    public function testAMerelyDisabledTrackKeepsItsFile(?int $removedDaysAgo): void
    {
        $id = $this->track('purge-test.gpx', deleted: false, removedDaysAgo: $removedDaysAgo, enabled: false);

        self::assertStringContainsString('(kept)', $this->execute(['--dry-run' => true])->getDisplay());
        $this->execute();

        self::assertTrue($this->tracks->fileExists('purge-test.gpx'));
        self::assertFalse($this->find(Track::class, $id)->isPurged());
    }

    /** Selbst mit einem falschen Zeitpunkt trifft der Lauf nichts Sichtbares. */
    public function testVisibleContentIsNeverTouched(): void
    {
        $trackId = $this->track('purge-test.gpx', deleted: false, removedDaysAgo: 100, enabled: true);
        $photoId = $this->photo('purge-test.jpg', deleted: false, enabled: true, removedDaysAgo: 100);

        $this->execute();

        self::assertTrue($this->tracks->fileExists('purge-test.gpx'));
        self::assertFalse($this->find(Track::class, $trackId)->isPurged());
        self::assertFalse($this->find(Photo::class, $photoId)->isPurged());
        self::assertFileExists($this->files[0]);
        self::assertFileExists($this->files[1]);
    }

    public function testAFileUsedByAVisibleTrackStays(): void
    {
        $id = $this->track('purge-test.gpx', deleted: true, removedDaysAgo: 29);
        $this->track('purge-test.gpx', deleted: false, removedDaysAgo: null, enabled: true);

        try {
            $this->execute();

            self::assertTrue($this->tracks->fileExists('purge-test.gpx'));
            self::assertNull($this->find(Track::class, $id)->getTrackFilename());
        } finally {
            $this->tracks->delete('purge-test.gpx');
        }
    }

    public function testAPhotoLosesFilesRenditionsAndCaptureData(): void
    {
        $id = $this->photo('purge-test.jpg', deleted: true, enabled: true, removedDaysAgo: 29);

        $this->execute();

        foreach ($this->files as $file) {
            self::assertFileDoesNotExist($file);
        }

        $photo = $this->find(Photo::class, $id);
        self::assertTrue($photo->isPurged());
        self::assertTrue($photo->isDeleted());
        self::assertNull($photo->getLatitude());
        self::assertNull($photo->getLongitude());
        self::assertNull($photo->getCoordinates());
        self::assertNull($photo->getLocation());
        self::assertNull($photo->getExifCamera());
    }

    /** Teilen sich zwei Zeilen eine Datei, bleibt die des sichtbaren Fotos. */
    public function testAPhotoFileUsedByAVisiblePhotoStays(): void
    {
        $this->photo('purge-test.jpg', deleted: true, enabled: true, removedDaysAgo: 29);
        $this->photo('purge-test.jpg', deleted: false, enabled: true, removedDaysAgo: null);

        $this->execute();

        foreach ($this->files as $file) {
            self::assertFileExists($file);
        }
    }

    public function testAPhotoHiddenByTheModerationStays(): void
    {
        $id = $this->photo('purge-test.jpg', deleted: false, enabled: false, removedDaysAgo: null);

        $this->execute();

        self::assertFalse($this->find(Photo::class, $id)->isPurged());
    }

    public function testTheRemovalTimeFollowsTheState(): void
    {
        $track = (new Track())->setEnabled(true);
        $track->setEnabled(false);
        self::assertNull($track->getRemovedAt(), 'Ausblenden allein startet keine Frist.');

        $track->setDeleted(true);
        self::assertNotNull($track->getRemovedAt());

        $track->setDeleted(false);
        self::assertNull($track->getRemovedAt());
    }

    public function testADeletedTrackKeepsItsRemovalTime(): void
    {
        $track = (new Track())->setEnabled(true)->setDeleted(true);
        $removedAt = $track->getRemovedAt();
        self::assertInstanceOf(\DateTime::class, $removedAt);

        $track->setEnabled(false)->setEnabled(true)->setDeleted(true);
        self::assertSame($removedAt, $track->getRemovedAt());
    }

    /**
     * @param array<string, mixed> $input
     */
    private function execute(array $input = []): CommandTester
    {
        $kernel = self::$kernel;
        self::assertNotNull($kernel);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $tester = new CommandTester((new Application($kernel))->find('criticalmass:removed-content:purge'));
        $tester->execute($input);

        return $tester;
    }

    private function track(string $filename, bool $deleted, ?int $removedDaysAgo, bool $enabled = true): int
    {
        $track = new Track();
        $track->setRide($this->first(Ride::class));
        $track->setUser($this->first(User::class));
        $track->setEnabled($enabled)->setDeleted($deleted);
        $track->setTrackFilename($filename);
        $track->setReviewed(true);
        $track->setDistance(20.0);
        $track->addTrackPolyline((new TrackPolyline())->setResolution(PolylineResolution::COARSE)->setPolyline('abc')->setNumPoints(2));
        $this->entityManager->persist($track);
        $this->entityManager->flush();

        $this->tracks->write($filename, 'gpx');
        $this->files[] = self::getContainer()->getParameter('upload_destination.track') . '/' . $filename;
        $this->setRemovedAt('track', (int) $track->getId(), $removedDaysAgo);

        return (int) $track->getId();
    }

    /** Legt an, was GpxService sich zu einer Datei merkt, und gibt den Schluessel zurueck. */
    private function rememberPointIndex(int $trackId, string $filename): string
    {
        $path = self::getContainer()->getParameter('upload_destination.track') . '/' . $filename;
        $key = sprintf('gpx_point_index_1_%d_%s_%d_%d', $trackId, sha1($filename), filemtime($path), filesize($path));
        $cache = self::getContainer()->get('cache.app');
        $cache->save($cache->getItem($key)->set('index'));

        return $key;
    }

    private function photo(string $imageName, bool $deleted, bool $enabled, ?int $removedDaysAgo): int
    {
        $photo = new Photo();
        $photo->setRide($this->first(Ride::class));
        $photo->setEnabled($enabled)->setDeleted($deleted);
        $photo->setImageName($imageName);
        $photo->setLatitude(53.5);
        $photo->setLongitude(9.9);
        $photo->setLocation('Hafen');
        $photo->setExifCamera('Kamera');
        $this->entityManager->persist($photo);
        $this->entityManager->flush();

        foreach ([self::getContainer()->getParameter('upload_destination.photo') . '/' . $imageName, self::getContainer()->getParameter('kernel.project_dir') . '/public/media/cache/gallery_photo_thumb/' . $imageName] as $file) {
            if (!is_dir(dirname($file))) {
                mkdir(dirname($file), 0775, true);
            }

            file_put_contents($file, 'image');
            $this->files[] = $file;
        }

        $this->setRemovedAt('photo', (int) $photo->getId(), $removedDaysAgo);

        return (int) $photo->getId();
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function first(string $class): object
    {
        $object = $this->entityManager->getRepository($class)->findOneBy([]);
        self::assertInstanceOf($class, $object);

        return $object;
    }

    private function setRemovedAt(string $table, int $id, ?int $daysAgo): void
    {
        $this->connection->executeStatement(
            sprintf('UPDATE %s SET removed_at = :at WHERE id = :id', $table),
            ['at' => null === $daysAgo ? null : gmdate('Y-m-d H:i:s', time() - $daysAgo * 86400), 'id' => $id],
        );
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function find(string $class, int $id): object
    {
        $this->entityManager->clear();
        $object = $this->entityManager->find($class, $id);
        self::assertInstanceOf($class, $object);

        return $object;
    }
}
