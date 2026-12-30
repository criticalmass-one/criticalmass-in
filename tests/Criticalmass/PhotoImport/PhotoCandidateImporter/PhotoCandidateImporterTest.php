<?php declare(strict_types=1);

namespace Tests\Criticalmass\PhotoImport\PhotoCandidateImporter;

use App\Criticalmass\PhotoImport\PhotoCandidateImporter\PhotoCandidateImporter;
use App\Criticalmass\UploadFaker\UploadFakerInterface;
use App\Entity\City;
use App\Entity\Photo;
use App\Entity\PhotoImportCandidate;
use App\Entity\Ride;
use App\Entity\User;
use App\Event\Photo\PhotoUploadedEvent;
use App\Repository\PhotoImportCandidateRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use League\Flysystem\FilesystemOperator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Vich\UploaderBundle\Handler\UploadHandlerInterface;

class PhotoCandidateImporterTest extends TestCase
{
    public function testImportsGalleryIntoPhotosAndCleansUp(): void
    {
        $candidate = $this->candidate('IMG_4711.heic', 'a1b2.jpg');
        $ride = $this->ride();

        $filesystem = $this->createMock(FilesystemOperator::class);
        $filesystem->method('fileExists')->willReturn(true);
        $filesystem->method('read')->willReturn('JPEGBYTES');
        $filesystem->expects(self::once())->method('delete')->with('a1b2.jpg');

        $uploadFaker = $this->createMock(UploadFakerInterface::class);
        // HEIC original is staged as JPEG, so the faked upload carries the .jpg name.
        $uploadFaker->expects(self::once())->method('fakeUpload')
            ->with(self::isInstanceOf(Photo::class), 'imageFile', 'JPEGBYTES', 'IMG_4711.jpg')
            ->willReturn('/tmp/whatever');
        $uploadFaker->expects(self::once())->method('discard')->with('/tmp/whatever');

        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->expects(self::once())->method('persist')->with(self::isInstanceOf(Photo::class));
        $manager->expects(self::once())->method('remove')->with($candidate);

        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects(self::once())->method('dispatch')
            ->with(self::isInstanceOf(PhotoUploadedEvent::class), PhotoUploadedEvent::NAME)
            ->willReturnArgument(0);

        $photos = $this->importer($manager, $uploadFaker, $dispatcher, $filesystem)->importGallery([$candidate], $ride);

        self::assertCount(1, $photos);
        self::assertSame($ride, $photos[0]->getRide());
        self::assertSame($ride->getCity(), $photos[0]->getCity());
    }

    public function testTheTemporaryCopyIsDiscardedWhenTheImportFails(): void
    {
        $filesystem = $this->createMock(FilesystemOperator::class);
        $filesystem->method('fileExists')->willReturn(true);
        $filesystem->method('read')->willReturn('JPEGBYTES');
        $filesystem->expects(self::never())->method('delete');

        $uploadFaker = $this->createMock(UploadFakerInterface::class);
        $uploadFaker->method('fakeUpload')->willReturn('/tmp/whatever');
        $uploadFaker->expects(self::once())->method('discard')->with('/tmp/whatever');

        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willThrowException(new \LogicException('failed'));

        $this->expectException(\RuntimeException::class);

        $this->importer($this->createMock(EntityManagerInterface::class), $uploadFaker, $dispatcher, $filesystem)
            ->importGallery([$this->candidate('photo.jpg', 'a1b2.jpg')], $this->ride());
    }

    public function testCandidateWithMissingStagedFileIsSkipped(): void
    {
        $candidate = $this->candidate('photo.jpg', 'gone.jpg');

        $filesystem = $this->createMock(FilesystemOperator::class);
        $filesystem->method('fileExists')->willReturn(false);
        $filesystem->expects(self::never())->method('read');
        $filesystem->expects(self::never())->method('delete');

        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->expects(self::never())->method('persist');
        $manager->expects(self::never())->method('remove');

        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $photos = $this->importer($manager, $this->createMock(UploadFakerInterface::class), $dispatcher, $filesystem)
            ->importGallery([$candidate], $this->ride());

        self::assertSame([], $photos);
    }

    public function testACandidateAnotherRequestHasConsumedIsNotImportedAgain(): void
    {
        $filesystem = $this->createMock(FilesystemOperator::class);
        $filesystem->method('fileExists')->willReturn(true);
        $filesystem->expects(self::never())->method('delete');

        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->expects(self::never())->method('persist');

        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $photos = $this->importer($manager, $this->createMock(UploadFakerInterface::class), $dispatcher, $filesystem, candidateExists: false)
            ->importGallery([$this->candidate('photo.jpg', 'a1b2.jpg')], $this->ride());

        self::assertSame([], $photos);
    }

    private function candidate(string $originalName, string $stagedFilename): PhotoImportCandidate
    {
        return (new PhotoImportCandidate())
            ->setUser($this->createMock(User::class))
            ->setFileHash('a1b2')
            ->setStagedFilename($stagedFilename)
            ->setOriginalName($originalName);
    }

    private function ride(): Ride
    {
        $ride = $this->createMock(Ride::class);
        $ride->method('getCity')->willReturn($this->createMock(City::class));

        return $ride;
    }

    private function importer(
        EntityManagerInterface&MockObject $manager,
        UploadFakerInterface $uploadFaker,
        EventDispatcherInterface $dispatcher,
        FilesystemOperator $filesystem,
        bool $candidateExists = true,
    ): PhotoCandidateImporter {
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($manager);
        $repository = $this->createMock(PhotoImportCandidateRepository::class);
        $repository->method('lockCandidate')->willReturn($candidateExists);
        $registry->method('getRepository')->willReturn($repository);
        $manager->method('wrapInTransaction')->willReturnCallback(static fn (callable $import): mixed => $import($manager));

        return new PhotoCandidateImporter($registry, $uploadFaker, $dispatcher, $filesystem, $this->createMock(UploadHandlerInterface::class), new NullLogger());
    }
}
