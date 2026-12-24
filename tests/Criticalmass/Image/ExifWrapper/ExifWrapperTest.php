<?php declare(strict_types=1);

namespace Tests\Criticalmass\Image\ExifWrapper;

use App\Criticalmass\Image\ExifWrapper\ExifWrapper;
use App\Entity\Photo;
use League\Flysystem\FilesystemOperator;
use PHPExif\Exif;
use PHPUnit\Framework\TestCase;

class ExifWrapperTest extends TestCase
{
    public function testTheTemporaryCopyIsRemovedWhenReadingFails(): void
    {
        $filesystem = $this->createMock(FilesystemOperator::class);
        $filesystem->method('read')->willReturn('JPEGBYTES');

        $wrapper = new class($filesystem) extends ExifWrapper {
            public ?string $path = null;
            public ?int $mode = null;

            public function readExifDataFromFile(mixed $filename): ?Exif
            {
                $this->path = $filename;
                $this->mode = fileperms($filename) & 0777;

                throw new \RuntimeException('unreadable');
            }
        };

        $photo = new Photo();
        $photo->setImageName('photo.jpg');

        try {
            $wrapper->getExifData($photo);
            self::fail('The exception must reach the caller.');
        } catch (\RuntimeException $exception) {
            self::assertSame('unreadable', $exception->getMessage());
        }

        self::assertSame(0600, $wrapper->mode);
        self::assertFileDoesNotExist((string) $wrapper->path);
    }
}
