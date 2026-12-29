<?php declare(strict_types=1);

namespace Tests\DependencyInjection;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Yaml\Yaml;

/**
 * Die Zählerstände der Drosseln liegen in einem eigenen Verzeichnis, das ein Deploy
 * nicht austauscht.
 */
class RateLimiterStorageTest extends KernelTestCase
{
    public function testTheCountersLieOutsideTheCacheDirectory(): void
    {
        $config = Yaml::parseFile(dirname(__DIR__, 2) . '/config/services.yaml', Yaml::PARSE_CUSTOM_TAGS);

        self::assertSame('%kernel.project_dir%/var/rate_limiter/%kernel.environment%', $config['parameters']['rate_limiter.directory']);
        self::assertContains('%rate_limiter.directory%', $config['services']['cache.rate_limiter']['arguments']);
    }

    public function testTheLimitersWriteToThatDirectory(): void
    {
        self::bootKernel();
        $directory = static::getContainer()->getParameter('rate_limiter.directory');
        self::assertIsString($directory);

        $files = static fn (): int => is_dir($directory)
            ? iterator_count(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)))
            : 0;

        /** @var RateLimiterFactoryInterface $factory */
        $factory = static::getContainer()->get('limiter.data_export');
        $limiter = $factory->create('storage-test-' . bin2hex(random_bytes(4)));
        $before = $files();

        $limiter->consume();
        self::assertSame($before + 1, $files());

        $limiter->reset();
    }
}
