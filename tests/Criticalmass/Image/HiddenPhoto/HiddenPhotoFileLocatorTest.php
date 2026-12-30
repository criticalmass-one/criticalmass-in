<?php declare(strict_types=1);

namespace Tests\Criticalmass\Image\HiddenPhoto;

use App\Criticalmass\Image\HiddenPhoto\HiddenPhotoFileLocator;
use App\Entity\Photo;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

class HiddenPhotoFileLocatorTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/hidden-photo-locator-' . bin2hex(random_bytes(6));

        foreach (['/project/public/photos', '/elsewhere', '/hidden/photos'] as $directory) {
            mkdir($this->root . $directory, 0777, true);
        }
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    public function testOriginalsAreFoundBelowPublicByDefault(): void
    {
        touch($this->root . '/project/public/photos/a.jpg');

        self::assertSame($this->root . '/project/public/photos/a.jpg', $this->locator(null)->locate($this->photo()));
    }

    /** PhotoFilePurger löscht, was allFiles() nennt — ein verlegtes Original darf dort nicht fehlen. */
    public function testOriginalsAreFoundInAConfiguredDirectory(): void
    {
        touch($this->root . '/elsewhere/a.jpg');
        touch($this->root . '/hidden/photos/a.jpg');

        self::assertSame(
            [$this->root . '/hidden/photos/a.jpg', $this->root . '/elsewhere/a.jpg'],
            $this->locator($this->root . '/elsewhere/')->allFiles($this->photo()),
        );
    }

    private function locator(?string $photoDirectory): HiddenPhotoFileLocator
    {
        return new HiddenPhotoFileLocator($this->root . '/hidden', $this->root . '/project', $photoDirectory);
    }

    private function photo(): Photo
    {
        $photo = new Photo();
        $photo->setImageName('a.jpg');

        return $photo;
    }
}
