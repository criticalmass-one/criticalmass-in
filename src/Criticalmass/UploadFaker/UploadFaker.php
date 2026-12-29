<?php declare(strict_types=1);

namespace App\Criticalmass\UploadFaker;

use Symfony\Component\HttpFoundation\File\UploadedFile;

class UploadFaker extends AbstractUploadFaker
{
    public function fakeUpload(FakeUploadable $uploadable, string $propertyName, string $fileContent, ?string $originalFilename = null): string
    {
        $tmpFilename = $this->generateFilename();

        $this->dumpContentToTmp($tmpFilename, $fileContent);

        $file = $this->createUploadedFile($tmpFilename, $originalFilename);

        $setMethodName = $this->generateSetMethodName($propertyName);

        $uploadable->$setMethodName($file);

        return $tmpFilename;
    }

    protected function generateSetMethodName(string $propertyName): string
    {
        return sprintf('set%s', ucfirst($propertyName));
    }

    protected function createUploadedFile(string $filename, string $originalFilename): UploadedFile
    {
        return new UploadedFile($filename, $originalFilename, null, null, true);
    }

    /** Legt die Datei mit Modus 0600 an; dumpFile() behält ihn bei. */
    protected function generateFilename(): string
    {
        return $this->filesystem->tempnam(sys_get_temp_dir(), 'upload-');
    }

    protected function dumpContentToTmp(string $filename, string $fileContent): UploadFaker
    {
        $this->filesystem->dumpFile($filename, $fileContent);

        return $this;
    }

    public function discard(string $tmpFilename): void
    {
        $this->filesystem->remove($tmpFilename);
    }
}
