<?php declare(strict_types=1);

namespace Tests\Criticalmass\MassTrackImport\FileTrackImporter;

use App\Criticalmass\Geo\Coord\Coord;
use App\Criticalmass\MassTrackImport\FileTrackImporter\FileTrackImporterInterface;
use App\Criticalmass\MassTrackImport\FileTrackImporter\TrackCandidateConsumedException;
use App\Criticalmass\MassTrackImport\FileTrackImporter\TrackImportFailedException;
use App\Entity\Ride;
use App\Entity\Track;
use App\Entity\TrackImportCandidate;
use App\Entity\User;
use App\Event\Track\TrackHiddenEvent;
use App\Event\Track\TrackUploadedEvent;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Events;
use League\Flysystem\FilesystemOperator;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Der Import gegen die echte Datenbank: Scheitert ein Schritt, steht danach alles wie vorher,
 * und der zweite Versuch legt genau einen Track an.
 */
class FileTrackImporterTransactionTest extends KernelTestCase
{
    private const string USER_EMAIL = 'testuser@criticalmass.in';

    private int $candidateId;
    private int $stravaTrackId;
    private int $rideId;
    private int $userId;
    private string $storagePath;
    private bool $failing = false;

    /** @var array<string, mixed> */
    private array $before;

    protected function setUp(): void
    {
        self::bootKernel();

        $user = $this->em()->getRepository(User::class)->findOneBy(['email' => self::USER_EMAIL]);
        self::assertInstanceOf(User::class, $user);
        $ride = $this->em()->getRepository(Ride::class)->findOneBy(['enabled' => true], ['dateTime' => 'ASC']);
        self::assertInstanceOf(Ride::class, $ride);

        $this->userId = (int) $user->getId();
        $this->rideId = (int) $ride->getId();

        $stravaTrack = (new Track())->setUser($user)->setRide($ride)
            ->setSource(Track::TRACK_SOURCE_STRAVA)->setStravaActivityId(98765432101);
        $this->em()->persist($stravaTrack);

        $candidate = $this->createCandidate($user, $ride);
        $this->em()->flush();

        $this->stravaTrackId = (int) $stravaTrack->getId();
        $this->candidateId = $candidate->getId();
        $this->storagePath = (string) $candidate->getTrackFilename();

        static::getContainer()->get('security.untracked_token_storage')->setToken(new UsernamePasswordToken($user, 'user', $user->getRoles()));

        $this->before = $this->state();
    }

    protected function tearDown(): void
    {
        $manager = static::getContainer()->get('doctrine')->resetManager();
        self::assertInstanceOf(EntityManagerInterface::class, $manager);

        // Nur Eigenes wegräumen, die Suite teilt sich die Datenbank.
        $fixtureTracks = array_diff(array_column($this->before['tracks'], 'id'), [$this->stravaTrackId]);

        foreach ($manager->getRepository(Track::class)->findBy(['user' => $this->userId, 'ride' => $this->rideId]) as $track) {
            if (!in_array($track->getId(), $fixtureTracks, true)) {
                $manager->remove($track);
            }
        }

        foreach ($manager->getRepository(TrackImportCandidate::class)->findBy(['trackFilename' => $this->storagePath]) as $candidate) {
            $manager->remove($candidate);
        }

        $manager->flush();

        if (0 === $this->before['participations']) {
            $this->connection()->delete('participation', ['ride_id' => $this->rideId]);
        }

        $this->connection()->update('ride', $this->before['ride'], ['id' => $this->rideId]);

        if ($this->filesystem()->fileExists($this->storagePath)) {
            $this->filesystem()->delete($this->storagePath);
        }

        parent::tearDown();
    }

    public function testTheImportConsumesTheCandidateAndHidesTheStravaTrack(): void
    {
        $track = $this->importer()->importCandidate($this->candidate());

        $this->assertImportedOnce();
        self::assertCount(3, $track->getTrackPolylines());
        self::assertFileExists($this->trackDirectory() . '/' . $track->getTrackFilename());
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function failingSteps(): iterable
    {
        yield 'der Track wird nicht gespeichert' => ['persist'];
        yield 'die Auswertung wirft' => ['enrichment'];
        yield 'eine Abfrage der Auswertung scheitert' => ['enrichment-query'];
        yield 'der Kandidat lässt sich nicht entfernen' => ['remove'];
        yield 'das Ausblenden des Strava-Tracks scheitert' => ['hide'];
        yield 'das COMMIT scheitert' => ['commit'];
    }

    #[DataProvider('failingSteps')]
    public function testAFailedStepLeavesEverythingAsBeforeAndCanBeRepeated(string $step): void
    {
        $this->failAt($step);

        try {
            $this->importer()->importCandidate($this->candidate());
            self::fail('The import must fail.');
        } catch (TrackImportFailedException) {
        }

        self::assertSame($this->before, $this->state());

        $this->failing = false;
        $this->importer()->importCandidate($this->candidate());

        $this->assertImportedOnce();
    }

    public function testACandidateConsumedMeanwhileIsNotImportedAgain(): void
    {
        $candidate = $this->candidate();
        $this->connection()->delete('track_candidate', ['id' => $this->candidateId]);
        $before = $this->state();

        try {
            $this->importer()->importCandidate($candidate);
            self::fail('The import must be refused.');
        } catch (TrackCandidateConsumedException) {
        }

        self::assertSame($before, $this->state());
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function lockedRows(): iterable
    {
        yield 'Kandidat' => ['track_candidate', 'FOR UPDATE'];
        yield 'Konto' => ['app_user', 'FOR UPDATE'];
        // So sperrt ein noch nicht gespeicherter Track eines anderen Kontos seine Tour.
        yield 'Tour' => ['ride', 'FOR KEY SHARE'];
    }

    #[DataProvider('lockedRows')]
    public function testTheImportWaitsForAParallelRequest(string $table, string $lock): void
    {
        $candidate = $this->candidate();
        $other = DriverManager::getConnection($this->connection()->getParams());
        $other->beginTransaction();
        $other->fetchOne(sprintf('SELECT id FROM %s WHERE id = ? %s', $table, $lock), [match ($table) {
            'app_user' => $this->userId,
            'ride' => $this->rideId,
            default => $this->candidateId,
        }]);

        // Statt endlos zu warten, bricht PostgreSQL ab.
        $this->connection()->executeStatement("SET lock_timeout = '200ms'");

        try {
            $this->importer()->importCandidate($candidate);
            self::fail('The import must wait for the lock.');
        } catch (TrackImportFailedException $exception) {
            self::assertStringContainsString('55P03', $exception->getMessage());
        } finally {
            $other->rollBack();
            $other->close();
            $this->connection()->executeStatement('RESET lock_timeout');
        }

        self::assertSame($this->before, $this->state());

        $this->importer()->importCandidate($this->candidate());
        $this->assertImportedOnce();
    }

    public function testAFileSharedWithAnotherCandidateIsKept(): void
    {
        $second = $this->createCandidate($this->em()->find(User::class, $this->userId), $this->em()->find(Ride::class, $this->rideId), $this->storagePath);
        $this->em()->flush();

        $this->importer()->importCandidate($this->candidate());
        self::assertTrue($this->filesystem()->fileExists($this->storagePath));

        $this->importer()->importCandidate($second);
        self::assertFalse($this->filesystem()->fileExists($this->storagePath));
    }

    public function testTheErrorOfAFailedQueryDoesNotCarryItsData(): void
    {
        $this->failAt('enrichment-query');

        try {
            $this->importer()->importCandidate($this->candidate());
            self::fail('The import must fail.');
        } catch (TrackImportFailedException $exception) {
            self::assertStringNotContainsString('53.55', $exception->getMessage());
            self::assertNull($exception->getPrevious());
        }
    }

    private function failAt(string $step): void
    {
        $this->failing = true;
        $connection = $this->connection();

        $listener = function () use ($step, $connection): void {
            if (!$this->failing) {
                return;
            }

            match ($step) {
                'enrichment-query' => $connection->executeStatement("SELECT CAST('53.55, 9.99' AS integer)"),
                // Fällt erst beim COMMIT auf.
                'commit' => $connection->executeStatement(
                    'CREATE TEMPORARY TABLE import_commit_probe (id INT UNIQUE DEFERRABLE INITIALLY DEFERRED); INSERT INTO import_commit_probe VALUES (1), (1)',
                ),
                default => throw new \RuntimeException('Schritt gescheitert'),
            };
        };

        if ('persist' === $step || 'remove' === $step) {
            $entityClass = 'persist' === $step ? Track::class : TrackImportCandidate::class;
            $doctrineListener = new class($listener, $entityClass) {
                /** @param class-string $entityClass */
                public function __construct(private readonly \Closure $listener, private readonly string $entityClass)
                {
                }

                public function postPersist(PostPersistEventArgs $args): void
                {
                    $this->run($args->getObject());
                }

                public function postRemove(PostRemoveEventArgs $args): void
                {
                    $this->run($args->getObject());
                }

                private function run(object $entity): void
                {
                    if ($entity instanceof $this->entityClass) {
                        ($this->listener)();
                    }
                }
            };
            $this->em()->getEventManager()->addEventListener('persist' === $step ? Events::postPersist : Events::postRemove, $doctrineListener);
        } else {
            // Nach dem TrackEventSubscriber, der unterwegs schon mehrmals flusht.
            static::getContainer()->get('event_dispatcher')->addListener('hide' === $step ? TrackHiddenEvent::NAME : TrackUploadedEvent::NAME, $listener, -100);
        }
    }

    private function assertImportedOnce(): void
    {
        $state = $this->state();

        self::assertCount(count($this->before['tracks']) + 1, $state['tracks']);
        self::assertCount(count($this->before['files']) + 1, $state['files']);
        self::assertSame(0, $state['candidates']);
        self::assertFalse($state['candidateFile']);

        $stravaTrack = $this->connection()->fetchAssociative('SELECT enabled, deleted FROM track WHERE id = ?', [$this->stravaTrackId]);
        self::assertSame(['enabled' => false, 'deleted' => false], $stravaTrack);
    }

    /**
     * Alles, was ein Import ändert, direkt aus Datenbank und Dateisystem gelesen.
     *
     * @return array<string, mixed>
     */
    private function state(): array
    {
        $connection = $this->connection();

        return [
            'tracks' => $connection->fetchAllAssociative('SELECT id, enabled, deleted FROM track WHERE ride_id = ? ORDER BY id', [$this->rideId]),
            'polylines' => $connection->fetchOne('SELECT COUNT(*) FROM track_polyline'),
            'estimates' => $connection->fetchOne('SELECT COUNT(*) FROM ride_estimate WHERE ride_id = ?', [$this->rideId]),
            'participations' => $connection->fetchOne('SELECT COUNT(*) FROM participation WHERE ride_id = ?', [$this->rideId]),
            'ride' => $connection->fetchAssociative('SELECT estimateddistance, estimatedduration, participationsnumberyes FROM ride WHERE id = ?', [$this->rideId]),
            'candidates' => $connection->fetchOne('SELECT COUNT(*) FROM track_candidate WHERE id = ?', [$this->candidateId]),
            'candidateFile' => $this->filesystem()->fileExists($this->storagePath),
            'files' => glob($this->trackDirectory() . '/*.*') ?: [],
        ];
    }

    private function createCandidate(User $user, Ride $ride, ?string $path = null): TrackImportCandidate
    {
        $hash = sha1(uniqid('atomic', true));

        if (null === $path) {
            $path = sprintf('candidates/%s.gpx', $hash);
            $this->filesystem()->write($path, $this->gpx());
        }

        $candidate = (new TrackImportCandidate())
            ->setUser($user)
            ->setRide($ride)
            ->setSource(TrackImportCandidate::CANDIDATE_SOURCE_UPLOAD)
            ->setType('Ride')
            ->setName('atomic-test')
            ->setOriginalName('atomic-test.gpx')
            ->setFileHash($hash)
            ->setTrackFilename($path)
            ->setStartDateTime(new \DateTime('2024-06-01 19:00:00'))
            ->setStartCoord(new Coord(53.55, 9.99))
            ->setEndCoord(new Coord(53.56, 9.99))
            ->setElapsedTime(3600)
            ->setDistance(5000.0)
            ->setPolyline('}_~iHnkxh@');

        $this->em()->persist($candidate);

        return $candidate;
    }

    private function gpx(): string
    {
        $gpx = '<?xml version="1.0" encoding="UTF-8"?><gpx version="1.1" creator="test"><trk><trkseg>';

        for ($i = 0; $i < 30; ++$i) {
            $gpx .= sprintf('<trkpt lat="%.6f" lon="%.6f"><time>2024-06-01T19:%02d:00Z</time></trkpt>', 53.55 + $i * 0.001, 9.99, $i);
        }

        return $gpx . '</trkseg></trk></gpx>';
    }

    private function candidate(): TrackImportCandidate
    {
        $candidate = $this->em()->find(TrackImportCandidate::class, $this->candidateId);
        self::assertInstanceOf(TrackImportCandidate::class, $candidate);

        return $candidate;
    }

    private function importer(): FileTrackImporterInterface
    {
        return static::getContainer()->get(FileTrackImporterInterface::class);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }

    private function connection(): Connection
    {
        return $this->em()->getConnection();
    }

    private function filesystem(): FilesystemOperator
    {
        return static::getContainer()->get('oneup_flysystem.flysystem_track_track_filesystem');
    }

    private function trackDirectory(): string
    {
        return (string) static::getContainer()->getParameter('upload_destination.track');
    }
}
