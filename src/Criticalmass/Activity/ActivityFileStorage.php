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

    /** Aufzeichnungen ohne Lage, siehe SensorRecordingCodec. */
    public const string SENSOR_SUFFIX = '.sensors.json.gz';

    public function write(User $user, string $fileHash, string $gpxXml): string
    {
        return $this->store($user, $fileHash, $gpxXml, '.gpx.gz');
    }

    public function writeSensors(User $user, string $fileHash, string $json): string
    {
        return $this->store($user, $fileHash, $json, self::SENSOR_SUFFIX);
    }

    private function store(User $user, string $fileHash, string $content, string $suffix): string
    {
        $packed = gzencode($content, 6);

        if (false === $packed) {
            throw new \RuntimeException('Die Datei konnte nicht gepackt werden.');
        }

        $path = sprintf('%d/%s/%s%s', $user->getId(), substr($fileHash, 0, 2), $fileHash, $suffix);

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
