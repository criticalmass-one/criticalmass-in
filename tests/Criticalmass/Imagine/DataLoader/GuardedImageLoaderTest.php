<?php declare(strict_types=1);

namespace Tests\Criticalmass\Imagine\DataLoader;

use App\Criticalmass\Imagine\DataLoader\AccessPolicy\ImageAccessPolicyInterface;
use App\Criticalmass\Imagine\DataLoader\AccessPolicy\PhotoImageAccessPolicy;
use App\Criticalmass\Imagine\DataLoader\GuardedImageLoader;
use App\Entity\Photo;
use App\Repository\PhotoRepository;
use Liip\ImagineBundle\Binary\Loader\LoaderInterface;
use Liip\ImagineBundle\Exception\Binary\Loader\NotLoadableException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationCredentialsNotFoundException;

class GuardedImageLoaderTest extends TestCase
{
    public function testRefusedPathNeverReachesTheStorage(): void
    {
        $inner = $this->createMock(LoaderInterface::class);
        $inner->expects(self::never())->method('find');

        $loader = new GuardedImageLoader($inner, $this->policy([]));

        $this->expectException(NotLoadableException::class);
        $loader->find('backup.jpg');
    }

    public function testAllowedPathIsLoadedWithoutLeadingSlash(): void
    {
        $inner = $this->createMock(LoaderInterface::class);
        $inner->expects(self::once())->method('find')->with('photo.jpg')->willReturn('binary');

        $loader = new GuardedImageLoader($inner, $this->policy(['photo.jpg']));

        // PhotoCache und der Twig-Filter reichen den Pfad mit Schraegstrich weiter.
        self::assertSame('binary', $loader->find('/photo.jpg'));
    }

    public function testEmptyPathIsRefused(): void
    {
        $loader = new GuardedImageLoader($this->createMock(LoaderInterface::class), $this->policy(['']));

        $this->expectException(NotLoadableException::class);
        $loader->find('/');
    }

    public function testPhotoPolicyAllowsOnlyTheCurrentImageOfAVisiblePhoto(): void
    {
        $visible = $this->photo('aktuell.jpg');
        $visible->setBackupName('original.jpg');

        $policy = new PhotoImageAccessPolicy(
            $this->repository(['aktuell.jpg' => [$visible]]),
            $this->authorizationChecker(false),
        );

        self::assertTrue($policy->isLoadable('aktuell.jpg'));
        self::assertFalse($policy->isLoadable('original.jpg'), 'Die Sicherung ist kein imageName');
        self::assertFalse($policy->isLoadable('verwaist.jpg'));
    }

    public function testPhotoPolicyRefusesDeletedPhotosEvenForEditors(): void
    {
        $deleted = $this->photo('weg.jpg')->setDeleted(true);

        $policy = new PhotoImageAccessPolicy($this->repository(['weg.jpg' => [$deleted]]), $this->authorizationChecker(true));

        self::assertFalse($policy->isLoadable('weg.jpg'));
    }

    public function testPhotoPolicyShowsDisabledPhotosOnlyToEditors(): void
    {
        $disabled = $this->photo('aus.jpg')->setEnabled(false);
        $repository = $this->repository(['aus.jpg' => [$disabled]]);

        self::assertFalse((new PhotoImageAccessPolicy($repository, $this->authorizationChecker(false)))->isLoadable('aus.jpg'));
        self::assertTrue((new PhotoImageAccessPolicy($repository, $this->authorizationChecker(true)))->isLoadable('aus.jpg'));
    }

    public function testPhotoPolicyWithoutFirewallRefusesDisabledPhotos(): void
    {
        $disabled = $this->photo('aus.jpg')->setEnabled(false);
        $checker = $this->createMock(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willThrowException(new AuthenticationCredentialsNotFoundException());

        $policy = new PhotoImageAccessPolicy($this->repository(['aus.jpg' => [$disabled]]), $checker);

        self::assertFalse($policy->isLoadable('aus.jpg'));
    }

    private function photo(string $imageName): Photo
    {
        $photo = new Photo();
        $photo->setImageName($imageName);

        return $photo;
    }

    /** @param list<string> $allowed */
    private function policy(array $allowed): ImageAccessPolicyInterface
    {
        return new class($allowed) implements ImageAccessPolicyInterface {
            /** @param list<string> $allowed */
            public function __construct(private readonly array $allowed)
            {
            }

            public function isLoadable(string $name): bool
            {
                return in_array($name, $this->allowed, true);
            }
        };
    }

    /** @param array<string, list<Photo>> $photosByImageName */
    private function repository(array $photosByImageName): PhotoRepository
    {
        $repository = $this->createMock(PhotoRepository::class);
        $repository->method('findBy')->willReturnCallback(
            static fn (array $criteria): array => $photosByImageName[$criteria['imageName']] ?? []
        );

        return $repository;
    }

    private function authorizationChecker(bool $granted): AuthorizationCheckerInterface
    {
        $checker = $this->createMock(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturn($granted);

        return $checker;
    }
}
