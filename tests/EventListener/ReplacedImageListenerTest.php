<?php declare(strict_types=1);

namespace Tests\EventListener;

use App\Criticalmass\Imagine\Rendition\ReplacedImageRenditions;
use App\Entity\City;
use App\Entity\Photo;
use App\Entity\Ride;
use App\Entity\User;
use App\EventListener\ReplacedImageListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\UnitOfWork;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class ReplacedImageListenerTest extends TestCase
{
    /** @var list<array{string, string}> */
    private array $removed = [];

    private function listener(): ReplacedImageListener
    {
        $renditions = $this->createStub(ReplacedImageRenditions::class);
        $renditions->method('remove')->willReturnCallback(function (string $class, string $name): bool {
            $this->removed[] = [$class, $name];

            return true;
        });

        return new ReplacedImageListener($renditions, new NullLogger());
    }

    /**
     * @param array<string, array{mixed, mixed}> $changeSet
     */
    private function flush(ReplacedImageListener $listener, object $entity, array $changeSet = [], ?callable $duringFlush = null, bool $delete = false): void
    {
        $unitOfWork = $this->createStub(UnitOfWork::class);
        $unitOfWork->method('getScheduledEntityUpdates')->willReturn($delete ? [] : [$entity]);
        $unitOfWork->method('getScheduledEntityDeletions')->willReturn($delete ? [$entity] : []);
        $unitOfWork->method('getEntityChangeSet')->willReturn($changeSet);

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getUnitOfWork')->willReturn($unitOfWork);

        $listener->onFlush(new OnFlushEventArgs($entityManager));
        self::assertSame([], $this->removed, 'Erst nach dem Speichern aufraeumen.');

        if (null !== $duringFlush) {
            $duringFlush();
        }

        $listener->postFlush(new PostFlushEventArgs($entityManager));
    }

    /** Vich setzt den neuen Namen erst in preUpdate, also nach onFlush. */
    public function testAnUploadThatReplacesTheImageRemovesTheOldRenditions(): void
    {
        foreach ([User::class => new User(), City::class => new City(), Ride::class => new Ride()] as $class => $entity) {
            $this->removed = [];
            $entity->setImageName('old.jpg');

            $this->flush($this->listener(), $entity, ['updatedAt' => [null, new \DateTime()]], static fn () => $entity->setImageName('new.jpg'));

            self::assertSame([[$class, 'old.jpg']], $this->removed);
        }
    }

    public function testANameChangedBeforeTheFlushCountsAsReplaced(): void
    {
        $user = (new User())->setImageName(null);

        $this->flush($this->listener(), $user, ['imageName' => ['old.jpg', null]]);

        self::assertSame([[User::class, 'old.jpg']], $this->removed);
    }

    public function testOtherChangesLeaveTheRenditionsAlone(): void
    {
        $this->flush($this->listener(), (new User())->setImageName('current.jpg'), ['username' => ['a', 'b']]);
        $this->flush($this->listener(), (new User())->setImageName('first.jpg'), ['imageName' => [null, 'first.jpg']]);

        self::assertSame([], $this->removed);
    }

    public function testPhotosAreIgnored(): void
    {
        $photo = (new Photo())->setImageName('new.jpg');

        $this->flush($this->listener(), $photo, ['imageName' => ['old.jpg', 'new.jpg']]);
        $this->flush($this->listener(), $photo, delete: true);

        self::assertSame([], $this->removed);
    }

    public function testDeletingTheRecordRemovesItsRenditions(): void
    {
        $this->flush($this->listener(), (new Ride())->setImageName('ride.jpg'), delete: true);

        self::assertSame([[Ride::class, 'ride.jpg']], $this->removed);
    }

    public function testASecondPassRunsOnceAfterTheResponse(): void
    {
        $listener = $this->listener();
        $this->flush($listener, new User(), ['imageName' => ['old.jpg', null]]);

        $listener->sweepAgain();
        $listener->sweepAgain();

        self::assertSame([[User::class, 'old.jpg'], [User::class, 'old.jpg']], $this->removed);
    }
}
