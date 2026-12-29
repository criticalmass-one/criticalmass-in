<?php declare(strict_types=1);

namespace Tests\Criticalmass\MassTrackImport\FileTrackImporter;

use App\Criticalmass\MassTrackImport\ExistingTracks\ExistingTrackFinder;
use App\Criticalmass\MassTrackImport\FileTrackImporter\FileTrackImporter;
use App\Criticalmass\MassTrackImport\FileTrackImporter\TrackImportFailedException;
use App\Criticalmass\UploadFaker\UploadFakerInterface;
use App\Entity\Ride;
use App\Entity\Track;
use App\Entity\TrackImportCandidate;
use App\Entity\User;
use App\Event\Track\TrackHiddenEvent;
use App\Event\Track\TrackUploadedEvent;
use App\Repository\TrackImportCandidateRepository;
use App\Repository\TrackRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToReadFile;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Vich\UploaderBundle\Handler\UploadHandlerInterface;

class FileTrackImporterTest extends TestCase
{
    public function testImportsGpxCandidateIntoTrackAndCleansUp(): void
    {
        $candidate = $this->candidate('my-ride.gpx', 'candidates/abc.gpx');

        $filesystem = $this->createMock(FilesystemOperator::class);
        $filesystem->method('fileExists')->willReturn(true);
        $filesystem->method('read')->willReturn('<gpx/>');
        $filesystem->expects(self::once())->method('delete')->with('candidates/abc.gpx');

        $uploadFaker = $this->createMock(UploadFakerInterface::class);
        $uploadFaker->expects(self::once())->method('fakeUpload')
            ->with(self::isInstanceOf(Track::class), 'trackFile', '<gpx/>', 'upload.gpx')
            ->willReturn('/tmp/whatever');
        $uploadFaker->expects(self::once())->method('discard')->with('/tmp/whatever');

        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->expects(self::once())->method('persist')->with(self::isInstanceOf(Track::class));
        $manager->expects(self::once())->method('remove')->with($candidate);

        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects(self::once())->method('dispatch')
            ->with(self::isInstanceOf(TrackUploadedEvent::class), TrackUploadedEvent::NAME)
            ->willReturnArgument(0);

        $track = $this->importer($manager, $uploadFaker, $dispatcher, $filesystem)->importCandidate($candidate);

        self::assertSame(Track::TRACK_SOURCE_GPX, $track->getSource());
        self::assertSame('tester', $track->getUsername());
    }

    public function testFitOriginalNameYieldsFitSource(): void
    {
        $candidate = $this->candidate('garmin-activity.fit', 'candidates/def.gpx');

        $filesystem = $this->createMock(FilesystemOperator::class);
        $filesystem->method('fileExists')->willReturn(true);
        $filesystem->method('read')->willReturn('<gpx/>');

        $track = $this->importer(
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(UploadFakerInterface::class),
            $this->dispatcherReturningEvent(),
            $filesystem,
        )->importCandidate($candidate);

        self::assertSame(Track::TRACK_SOURCE_FIT, $track->getSource());
    }

    public function testAStravaTrackOfTheSameRideIsHiddenNotDeleted(): void
    {
        $candidate = $this->candidate('ride.fit', 'candidates/ghi.gpx');

        $stravaTrack = (new Track())->setStravaActivityId(12345678901);
        $legacyFileTrack = (new Track())->setStravaActivityId(0);

        $filesystem = $this->createMock(FilesystemOperator::class);
        $filesystem->method('fileExists')->willReturn(true);
        $filesystem->method('read')->willReturn('<gpx/>');

        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->expects(self::once())->method('remove')->with($candidate);

        $dispatched = [];
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnCallback(static function (object $event, string $name) use (&$dispatched): object {
            $dispatched[] = $name;

            return $event;
        });

        $this->importer($manager, $this->createMock(UploadFakerInterface::class), $dispatcher, $filesystem, [$stravaTrack, $legacyFileTrack])
            ->importCandidate($candidate);

        self::assertFalse($stravaTrack->getEnabled());
        self::assertFalse($stravaTrack->getDeleted());
        self::assertTrue($legacyFileTrack->getEnabled(), 'Strava-ID 0 ist kein Strava-Track.');
        self::assertSame([TrackUploadedEvent::NAME, TrackHiddenEvent::NAME], $dispatched);
    }

    public function testTheCandidateFileIsDeletedAfterTheCommit(): void
    {
        $steps = [];

        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->method('remove')->willReturnCallback(static function () use (&$steps): void {
            $steps[] = 'remove candidate';
        });

        $filesystem = $this->filesystem();
        $filesystem->expects(self::once())->method('delete')->willReturnCallback(static function () use (&$steps): void {
            $steps[] = 'delete file';
        });

        $this->importer($manager, $this->createMock(UploadFakerInterface::class), $this->dispatcherReturningEvent(), $filesystem, onCommit: static function () use (&$steps): void {
            $steps[] = 'commit';
        })->importCandidate($this->candidate('ride.gpx', 'candidates/a.gpx'));

        self::assertSame(['remove candidate', 'commit', 'delete file'], $steps);
    }

    public function testAFileAnotherCandidateNeedsIsKept(): void
    {
        $filesystem = $this->filesystem();
        $filesystem->expects(self::never())->method('delete');

        $this->importer(
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(UploadFakerInterface::class),
            $this->dispatcherReturningEvent(),
            $filesystem,
            fileReferenced: true,
        )->importCandidate($this->candidate('ride.gpx', 'candidates/shared.gpx'));
    }

    public function testAFailedFileDeletionDoesNotFailTheImport(): void
    {
        $filesystem = $this->filesystem();
        $filesystem->method('delete')->willThrowException(UnableToDeleteFile::atLocation('candidates/a.gpx'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning');

        $track = $this->importer(
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(UploadFakerInterface::class),
            $this->dispatcherReturningEvent(),
            $filesystem,
            logger: $logger,
        )->importCandidate($this->candidate('ride.gpx', 'candidates/a.gpx'));

        self::assertSame('tester', $track->getUsername());
    }

    public function testAnUnreadableFileFailsWithoutTouchingAnything(): void
    {
        $filesystem = $this->createMock(FilesystemOperator::class);
        $filesystem->method('fileExists')->willReturn(true);
        $filesystem->method('read')->willThrowException(UnableToReadFile::fromLocation('candidates/a.gpx'));
        $filesystem->expects(self::never())->method('delete');

        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->expects(self::never())->method('persist');

        $uploadHandler = $this->createMock(UploadHandlerInterface::class);
        $uploadHandler->expects(self::never())->method('remove');

        $this->expectException(TrackImportFailedException::class);

        $this->importer($manager, $this->createMock(UploadFakerInterface::class), $this->dispatcherReturningEvent(), $filesystem, uploadHandler: $uploadHandler)
            ->importCandidate($this->candidate('ride.gpx', 'candidates/a.gpx'));
    }

    /**
     * Reißt die Verbindung beim COMMIT ab, kann der Track trotzdem gespeichert sein.
     */
    public function testTheTrackFileIsKeptWhileARowPointsToIt(): void
    {
        $uploadHandler = $this->createMock(UploadHandlerInterface::class);
        $uploadHandler->expects(self::never())->method('remove');

        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->method('persist')->willReturnCallback(static function (Track $track): void {
            $track->setTrackFilename('stored.gpx');
        });

        $this->expectException(TrackImportFailedException::class);

        $this->importer(
            $manager,
            $this->createMock(UploadFakerInterface::class),
            $this->dispatcherReturningEvent(),
            $this->filesystem(),
            onCommit: static fn () => throw new \RuntimeException('connection lost'),
            uploadHandler: $uploadHandler,
            tracksWithFile: [new Track()],
        )->importCandidate($this->candidate('ride.gpx', 'candidates/a.gpx'));
    }

    public function testCandidateWithoutRideThrows(): void
    {
        $candidate = (new TrackImportCandidate())->setTrackFilename('candidates/x.gpx');

        $this->expectException(\RuntimeException::class);

        $this->importer(
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(UploadFakerInterface::class),
            $this->createMock(EventDispatcherInterface::class),
            $this->createMock(FilesystemOperator::class),
        )->importCandidate($candidate);
    }

    private function candidate(string $originalName, string $storagePath): TrackImportCandidate
    {
        $user = $this->createMock(User::class);
        $user->method('getUsername')->willReturn('tester');

        return (new TrackImportCandidate())
            ->setUser($user)
            ->setRide($this->createMock(Ride::class))
            ->setOriginalName($originalName)
            ->setTrackFilename($storagePath);
    }

    private function dispatcherReturningEvent(): EventDispatcherInterface
    {
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnArgument(0);

        return $dispatcher;
    }

    private function filesystem(): MockObject&FilesystemOperator
    {
        $filesystem = $this->createMock(FilesystemOperator::class);
        $filesystem->method('fileExists')->willReturn(true);
        $filesystem->method('read')->willReturn('<gpx/>');

        return $filesystem;
    }

    /**
     * @param list<Track> $existingTracks
     * @param list<Track> $tracksWithFile Zeilen, die nach einem Fehler auf die neue Datei zeigen
     */
    private function importer(
        MockObject&EntityManagerInterface $manager,
        UploadFakerInterface $uploadFaker,
        EventDispatcherInterface $dispatcher,
        FilesystemOperator $filesystem,
        array $existingTracks = [],
        ?\Closure $onCommit = null,
        bool $fileReferenced = false,
        ?UploadHandlerInterface $uploadHandler = null,
        array $tracksWithFile = [],
        ?LoggerInterface $logger = null,
    ): FileTrackImporter {
        $manager->method('wrapInTransaction')->willReturnCallback(static function (callable $function) use ($manager, $onCommit): mixed {
            $result = $function($manager);

            if (null !== $onCommit) {
                $onCommit();
            }

            return $result;
        });

        $candidateRepository = $this->createMock(TrackImportCandidateRepository::class);
        $candidateRepository->method('lockCandidate')->willReturn(true);
        $candidateRepository->method('isTrackFileReferenced')->willReturn($fileReferenced);

        $storedTracks = $this->createMock(EntityRepository::class);
        $storedTracks->method('findBy')->willReturn($tracksWithFile);

        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($manager);
        $registry->method('getRepository')->willReturnMap([
            [TrackImportCandidate::class, null, $candidateRepository],
            [Track::class, null, $storedTracks],
        ]);

        $trackRepository = $this->createMock(TrackRepository::class);
        $trackRepository->method('findVisibleByUserAndRide')->willReturn($existingTracks);

        return new FileTrackImporter(
            $registry,
            $uploadFaker,
            $dispatcher,
            $filesystem,
            new ExistingTrackFinder($trackRepository),
            $uploadHandler ?? $this->createMock(UploadHandlerInterface::class),
            $logger ?? new NullLogger(),
        );
    }
}
