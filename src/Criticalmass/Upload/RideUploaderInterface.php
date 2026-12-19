<?php declare(strict_types=1);

namespace App\Criticalmass\Upload;

use App\Entity\Ride;
use App\Entity\User;

interface RideUploaderInterface
{
    /**
     * @throws \RuntimeException mit einem Text für die Oberfläche, wenn die Datei nicht zur Tour passt oder unlesbar ist
     */
    public function upload(string $filePath, string $originalName, User $user, Ride $ride): UploadResult;
}
