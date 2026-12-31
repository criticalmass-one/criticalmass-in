<?php declare(strict_types=1);

namespace Tests\Criticalmass\Imagine\CacheResolver;

use App\Criticalmass\Imagine\CacheResolver\ReplacedImageCacheResolver;
use Doctrine\DBAL\Connection;
use Liip\ImagineBundle\Imagine\Cache\Resolver\ResolverInterface;
use Liip\ImagineBundle\Imagine\Filter\FilterConfiguration;
use Liip\ImagineBundle\Model\Binary;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Yaml\Yaml;

final class ReplacedImageCacheResolverTest extends TestCase
{
    /** @var list<array{array<string>, array<string>}> */
    private array $removed = [];

    /** @var list<string> */
    private array $queries = [];

    private function store(string $name, string $filter, bool $registered): void
    {
        $inner = $this->createMock(ResolverInterface::class);
        $inner->expects(self::once())->method('store');
        $inner->method('remove')->willReturnCallback(function (array $paths, array $filters): void {
            $this->removed[] = [$paths, $filters];
        });

        $connection = $this->createStub(Connection::class);
        $connection->method('fetchOne')->willReturnCallback(function (string $sql) use ($registered): int|false {
            $this->queries[] = $sql;

            return $registered ? 1 : false;
        });

        $config = Yaml::parseFile(dirname(__DIR__, 4) . '/config/packages/liip_imagine.yaml');
        $resolver = new ReplacedImageCacheResolver($inner, $connection, new FilterConfiguration($config['liip_imagine']['filter_sets']), new NullLogger());

        $resolver->store(new Binary('', 'image/jpeg', 'jpeg'), $name, $filter);
    }

    /** @return iterable<string, array{string, string}> */
    public static function filters(): iterable
    {
        yield 'user' => ['user_profile_photo_small', 'app_user'];
        yield 'city' => ['city_facebook_preview_image', 'city'];
        yield 'ride' => ['ride_photo_preview', 'ride'];
    }

    /** @return iterable<string, array{string}> */
    public static function filterNames(): iterable
    {
        foreach (self::filters() as $name => [$filter]) {
            yield $name => [$filter];
        }
    }

    #[DataProvider('filters')]
    public function testARenditionOfAnImageReplacedMeanwhileIsRemoved(string $filter, string $table): void
    {
        $this->store('/old.jpg', $filter, false);

        self::assertSame([[['old.jpg'], [$filter]]], $this->removed);
        self::assertStringContainsString('FROM ' . $table . ' ', $this->queries[0]);
    }

    #[DataProvider('filterNames')]
    public function testARenditionOfTheCurrentImageStays(string $filter): void
    {
        $this->store('current.jpg', $filter, true);

        self::assertCount(1, $this->queries);
        self::assertSame([], $this->removed);
    }

    /** Fuer rund 1.000 Fotos ist die Fassung die einzige Kopie. */
    public function testRenditionsOfPhotosAreNeverTouched(): void
    {
        foreach (['gallery_photo_thumb', 'gallery_photo_standard', 'gallery_photo_large', 'gallery_photo_blurred'] as $filter) {
            $this->store('photo.jpg', $filter, false);
        }

        self::assertSame([], $this->queries);
        self::assertSame([], $this->removed);
    }

    public function testNothingIsRemovedWithoutAPlainFileName(): void
    {
        foreach (['', '/', 'a/b.jpg'] as $name) {
            $this->store($name, 'user_profile_photo_small', false);
        }

        self::assertSame([], $this->removed);
    }
}
