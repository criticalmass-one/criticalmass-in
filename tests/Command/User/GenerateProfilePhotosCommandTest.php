<?php declare(strict_types=1);

namespace Tests\Command\User;

use App\Command\GenerateProfilePhotosCommand;
use App\Criticalmass\ProfilePhotoGenerator\ProfilePhotoGeneratorInterface;
use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class GenerateProfilePhotosCommandTest extends TestCase
{
    public function testOverwritingDiscardsTheFormerImagesAndSkipsUploadedOnes(): void
    {
        $user = (new User())->setUsername('someone');
        $user->setImageName('former.jpg');
        $steps = [];

        $repository = $this->createMock(UserRepository::class);
        $repository->expects(self::once())->method('findBy')->with(['ownProfilePhoto' => false])->willReturn([$user]);

        $manager = $this->createStub(ObjectManager::class);
        $manager->method('flush')->willReturnCallback(static function () use (&$steps): void {
            $steps[] = 'flush';
        });

        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getRepository')->willReturn($repository);
        $registry->method('getManager')->willReturn($manager);

        $generator = $this->createStub(ProfilePhotoGeneratorInterface::class);
        $generator->method('setUser')->willReturnSelf();
        $generator->method('generate')->willReturnCallback(static function () use ($user): string {
            $user->setImageName('new.jpg');

            return 'new.jpg';
        });
        $generator->method('discard')->willReturnCallback(static function (string $filename) use (&$steps): void {
            $steps[] = 'discard ' . $filename;
        });

        self::assertSame(0, (new CommandTester(new GenerateProfilePhotosCommand($registry, $generator)))->execute(['--overwrite' => true]));
        self::assertSame(['flush', 'discard former.jpg'], $steps);
    }
}
