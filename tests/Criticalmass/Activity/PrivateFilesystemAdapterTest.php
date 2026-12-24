<?php declare(strict_types=1);

namespace Tests\Criticalmass\Activity;

use App\Criticalmass\Activity\PrivateFilesystemAdapter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

class PrivateFilesystemAdapterTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/activities-cache-test-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testTheDirectoryIsOnlyForTheOwner(): void
    {
        $adapter = new PrivateFilesystemAdapter('pool', 60, $this->directory);

        self::assertSame('wert', $adapter->get('schluessel', static fn (): string => 'wert'));
        self::assertSame('wert', $adapter->get('schluessel', static fn (): string => 'neu'));
        self::assertSame(0700, fileperms($this->directory) & 0777);
    }

    public function testAnExistingDirectoryIsClosed(): void
    {
        mkdir($this->directory, 0755);
        chmod($this->directory, 0755);

        new PrivateFilesystemAdapter('pool', 60, $this->directory);
        clearstatcache();

        self::assertSame(0700, fileperms($this->directory) & 0777);
    }
}
