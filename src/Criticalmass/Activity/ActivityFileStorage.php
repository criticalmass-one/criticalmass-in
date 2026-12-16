<?php declare(strict_types=1);

namespace App\Criticalmass\Activity;

use App\Entity\User;
use League\Flysystem\FilesystemOperator;

/**
 * Legt die GPX-Dateien der Aktivitäten ab — gepackt und außerhalb des Web-Verzeichnisses,
 * denn sie zeigen, wo jemand wohnt. Aus FIT umgewandeltes GPX ist ein Vielfaches größer
 * als das Original; gepackt bleibt es in derselben Größenordnung.
 */
class ActivityFileStorage
{
    public function __construct(
        private readonly FilesystemOperator $activityFilesystem,
    ) {
    }

    public function write(User $user, string $fileHash, string $gpxXml): string
    {
        $packed = gzencode($gpxXml, 6);

        if (false === $packed) {
            throw new \RuntimeException('Die Datei konnte nicht gepackt werden.');
        }

        $path = sprintf('%d/%s/%s.gpx.gz', $user->getId(), substr($fileHash, 0, 2), $fileHash);

        $this->activityFilesystem->write($path, $packed);

        return $path;
    }

    public function read(string $path): string
    {
        $gpxXml = @gzdecode($this->activityFilesystem->read($path));

        if (false === $gpxXml) {
            throw new \RuntimeException(sprintf('Die Datei %s konnte nicht entpackt werden.', $path));
        }

        return $gpxXml;
    }

    public function delete(string $path): void
    {
        $this->activityFilesystem->delete($path);
    }
}
