<?php declare(strict_types=1);

namespace App\Criticalmass\Image\ExifWrapper;

use App\Entity\Photo;
use League\Flysystem\FilesystemOperator;
use PHPExif\Exif;
use PHPExif\Reader\Reader;
use Symfony\Component\Filesystem\Filesystem as SymfonyFilesystem;

class ExifWrapper implements ExifWrapperInterface
{
    /** @var SymfonyFilesystem $symfonyFilesystem */
    protected $symfonyFilesystem;

    public function __construct(
        protected readonly FilesystemOperator $flysystemFilesystem)
    {
        $this->symfonyFilesystem = new SymfonyFilesystem();
    }

    public function getExifData(Photo $photo): ?Exif
    {
        $filename = $this->dumpFileToTmp($photo);

        try {
            return $this->readExifDataFromFile($filename);
        } finally {
            $this->deleteTmpFile($filename);
        }
    }

    protected function dumpFileToTmp(Photo $photo): string
    {
        $imageContent = $this->flysystemFilesystem->read($photo->getImageName());

        // tempnam() legt mit Modus 0600 an, dumpFile() behält ihn bei.
        $path = $this->symfonyFilesystem->tempnam(sys_get_temp_dir(), 'photo-exif-');

        $this->symfonyFilesystem->dumpFile($path, $imageContent);

        return $path;
    }

    public function readExifDataFromFile($filename): ?Exif
    {
        $reader = Reader::factory(Reader::TYPE_NATIVE);
        $exif = $reader->read($filename);

        if ($exif !== false) {
            return $exif;
        }

        return null;
    }

    protected function deleteTmpFile($filename): ExifWrapper
    {
        $this->symfonyFilesystem->remove($filename);

        return $this;
    }
}
