<?php declare(strict_types=1);

namespace App\Criticalmass\UploadFaker;

interface UploadFakerInterface
{
    /**
     * @return string Pfad der temporären Datei; der Aufrufer löscht sie mit discard(), sobald
     *                Vich sie gespeichert hat und niemand sie mehr liest
     */
    public function fakeUpload(FakeUploadable $uploadable, string $propertyName, string $fileContent, ?string $originalFilename = null): string;

    public function discard(string $tmpFilename): void;
}