<?php declare(strict_types=1);

namespace Tests\Criticalmass\Imagine\Rendition;

use App\Criticalmass\Image\HiddenPhoto\HiddenPhotoCache;
use App\Criticalmass\Imagine\Rendition\ReplacedImageRenditions;
use App\Entity\City;
use App\Entity\Photo;
use App\Entity\Ride;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Liip\ImagineBundle\Imagine\Filter\FilterConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class ReplacedImageRenditionsTest extends TestCase
{
    /** @var list<array{list<string>, list<string>}> */
    private array $removed = [];

    /** @var list<string> private Fassungen */
    private array $discarded = [];

    /**
     * @param array<class-string, list<string>> $namesInUse
     */
    private function renditions(array $namesInUse = []): ReplacedImageRenditions
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturnCallback(function (string $class) use ($namesInUse): EntityRepository {
            $repository = $this->createStub(EntityRepository::class);
            $repository->method('count')->willReturnCallback(static fn (array $criteria): int => in_array(current($criteria), $namesInUse[$class] ?? [], true) ? 1 : 0);

            return $repository;
        });

        $cacheManager = $this->createStub(CacheManager::class);
        $cacheManager->method('remove')->willReturnCallback(function (array $paths, array $filters): void {
            $this->removed[] = [$paths, $filters];
        });

        $hiddenPhotoCache = $this->createStub(HiddenPhotoCache::class);
        $hiddenPhotoCache->method('discardPrivateRenditionsOfName')->willReturnCallback(function (string $name): int {
            $this->discarded[] = $name;

            return 1;
        });

        // Die echte Konfiguration: Ein neuer Filter soll ohne Zutun mitgeraeumt werden.
        $config = Yaml::parseFile(dirname(__DIR__, 4) . '/config/packages/liip_imagine.yaml');

        return new ReplacedImageRenditions($entityManager, $cacheManager, new FilterConfiguration($config['liip_imagine']['filter_sets']), $hiddenPhotoCache);
    }

    /** @return iterable<string, array{class-string, list<string>}> */
    public static function classes(): iterable
    {
        yield 'user' => [User::class, ['user_profile_photo_medium', 'user_profile_photo_small', 'user_profile_photo_timelapse']];
        yield 'city' => [City::class, ['city_image_wide', 'city_facebook_preview_image', 'city_twitter_summary_large_image']];
        yield 'ride' => [Ride::class, ['ride_image_wide', 'ride_photo_preview', 'facebook_preview_image', 'twitter_summary_large_image']];
    }

    /**
     * @param class-string $class
     * @param list<string> $filters
     */
    #[DataProvider('classes')]
    public function testOnlyTheOldNameInTheFiltersOfItsOwnStorageIsRemoved(string $class, array $filters): void
    {
        self::assertTrue($this->renditions()->remove($class, 'old.jpg'));
        self::assertSame([[['old.jpg'], $filters]], $this->removed);
        self::assertSame(['old.jpg'], $this->discarded);
    }

    public function testRenditionsOfPhotosAreNeverRemoved(): void
    {
        self::assertNull(ReplacedImageRenditions::imageClassOf(new Photo()));
        self::assertSame([], $this->renditions()->filtersOf(Photo::class));
        self::assertFalse($this->renditions()->remove(Photo::class, 'photo.jpg'));

        foreach ([User::class, City::class, Ride::class] as $class) {
            foreach ($this->renditions()->filtersOf($class) as $filter) {
                self::assertStringStartsNotWith('gallery_photo_', $filter);
            }

            self::assertFalse($this->renditions([Photo::class => ['photo.jpg']])->remove($class, 'photo.jpg'));
        }

        self::assertSame([], $this->removed);
    }

    /** @return iterable<string, array{string}> */
    public static function namesThatAreNoFileName(): iterable
    {
        foreach (['', ' ', '0', '.', '..', '/', '/old.jpg', '../old.jpg', 'a/b.jpg', "a\0.jpg"] as $name) {
            yield json_encode($name, JSON_THROW_ON_ERROR) => [$name];
        }
    }

    #[DataProvider('namesThatAreNoFileName')]
    public function testNothingIsRemovedWithoutAPlainFileName(string $name): void
    {
        self::assertFalse($this->renditions()->remove(User::class, $name));
        self::assertSame([], $this->removed);
    }

    public function testAnImageStillInUseKeepsItsRenditions(): void
    {
        self::assertFalse($this->renditions([Ride::class => ['shared.jpg']])->remove(Ride::class, 'shared.jpg'));
        self::assertSame([], $this->removed);
        self::assertSame([], $this->discarded);
    }
}
