<?php declare(strict_types=1);

namespace Tests\Criticalmass\Imagine\DataLoader;

use App\Criticalmass\Imagine\DataLoader\AccessPolicy\ImageAccessPolicyInterface;
use App\Criticalmass\Imagine\DataLoader\AccessPolicy\PhotoImageAccessPolicy;
use App\Criticalmass\Imagine\DataLoader\GuardedImageLoader;
use App\Criticalmass\Imagine\DataLoader\ImageRejectedException;
use App\Entity\Photo;
use App\Entity\Ride;
use App\Repository\PhotoRepository;
use Liip\ImagineBundle\Binary\Loader\LoaderInterface;
use Liip\ImagineBundle\Model\Binary;
use Tests\Criticalmass\Image\Guard\ImageBombGuardTest;
use Liip\ImagineBundle\Exception\Binary\Loader\NotLoadableException;
use PHPUnit\Framework\TestCase;

class GuardedImageLoaderTest extends TestCase
{
    private const string ONE_PIXEL_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    public function testRefusedPathNeverReachesTheStorage(): void
    {
        $inner = $this->createMock(LoaderInterface::class);
        $inner->expects(self::never())->method('find');

        $loader = new GuardedImageLoader($inner, $this->policy([]));

        try {
            $loader->find('backup.jpg');
            self::fail('Der Pfad haette abgelehnt werden muessen.');
        } catch (NotLoadableException $exception) {
            // Eine Ablehnung durch die Zugriffsregel ist kein Bildfehler (Einwand zu #1674).
            self::assertNotInstanceOf(ImageRejectedException::class, $exception);
        }
    }

    public function testAllowedPathIsLoadedWithoutLeadingSlash(): void
    {
        $inner = $this->createMock(LoaderInterface::class);
        $binary = new Binary(base64_decode(self::ONE_PIXEL_PNG), 'image/png', 'png');
        $inner->expects(self::once())->method('find')->with('photo.jpg')->willReturn($binary);

        $loader = new GuardedImageLoader($inner, $this->policy(['photo.jpg']));

        // PhotoCache und der Twig-Filter reichen den Pfad mit Schraegstrich weiter.
        self::assertSame($binary, $loader->find('/photo.jpg'));
    }

    /**
     * Fund G2: Die anonyme Resolve-Route reichte jede Datei an ImageMagick weiter,
     * auch eine Bildbombe. Jetzt endet sie vorher mit "nicht ladbar" (404).
     */
    public function testAnImageBombIsNotHandedToImageMagick(): void
    {
        $inner = $this->createMock(LoaderInterface::class);
        $inner->method('find')->willReturn(new Binary(ImageBombGuardTest::png(100_000, 100_000), 'image/png', 'png'));

        $loader = new GuardedImageLoader($inner, $this->policy(['bomb.png']));

        // Nur diese Unterklasse merkt sich das RenditionGate als Bildfehler.
        $this->expectException(ImageRejectedException::class);
        $loader->find('bomb.png');
    }

    public function testAManyFrameGifIsNotHandedToImageMagickEither(): void
    {
        $inner = $this->createMock(LoaderInterface::class);
        $inner->method('find')->willReturn(ImageBombGuardTest::gif(1000));

        $loader = new GuardedImageLoader($inner, $this->policy(['anim.gif']));

        $this->expectException(NotLoadableException::class);
        $loader->find('anim.gif');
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

        $policy = new PhotoImageAccessPolicy($this->repository(['aktuell.jpg' => [$visible]]));

        self::assertTrue($policy->isLoadable('aktuell.jpg'));
        self::assertFalse($policy->isLoadable('original.jpg'), 'Die Sicherung ist kein imageName');
        self::assertFalse($policy->isLoadable('verwaist.jpg'));
    }

    public function testPhotoPolicyRefusesDeletedPhotos(): void
    {
        $deleted = $this->photo('weg.jpg')->setDeleted(true);

        self::assertFalse((new PhotoImageAccessPolicy($this->repository(['weg.jpg' => [$deleted]])))->isLoadable('weg.jpg'));
    }

    /**
     * F16: Auch nicht fuer Bearbeitende — jede Fassung landet unter
     * public/media/cache, und nginx liefert sie jedem aus.
     */
    public function testPhotoPolicyRefusesDisabledPhotosForEveryone(): void
    {
        $disabled = $this->photo('aus.jpg')->setEnabled(false);

        self::assertFalse((new PhotoImageAccessPolicy($this->repository(['aus.jpg' => [$disabled]])))->isLoadable('aus.jpg'));
    }

    /** F27: Touren mit eingeschraenktem Fotozugriff. */
    public function testPhotoPolicyRefusesPhotosOfRestrictedRides(): void
    {
        $ride = new Ride();
        $ride->setRestrictedPhotoAccess(true);
        $restricted = $this->photo('nur-angemeldet.jpg')->setRide($ride);

        self::assertFalse((new PhotoImageAccessPolicy($this->repository(['nur-angemeldet.jpg' => [$restricted]])))->isLoadable('nur-angemeldet.jpg'));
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
}
