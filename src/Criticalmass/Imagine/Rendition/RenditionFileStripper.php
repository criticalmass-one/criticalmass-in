<?php declare(strict_types=1);

namespace App\Criticalmass\Imagine\Rendition;

use App\Criticalmass\Image\Metadata\MetadataStripper;
use App\Criticalmass\Image\Metadata\UnreadableImageException;

/**
 * Entfernt die Metadaten einer vorhandenen Bildfassung, ohne das Bild neu zu
 * kodieren.
 *
 * Fuer rund 1.000 Fotos ist die Fassung die einzige Kopie. Deshalb wird die
 * Datei nie geoeffnet beschrieben und nie geloescht: Der neue Inhalt entsteht
 * vollstaendig in einer Datei daneben, wird zurueckgelesen und geprueft und
 * ersetzt die alte erst dann per rename(). Bis dahin fuehrt jeder Fehler nur
 * dazu, dass die Datei daneben wieder verschwindet.
 *
 * Der Aenderungszeitpunkt wird bewusst nicht uebernommen: An ihm erkennen
 * Browser beim Nachfragen, dass ihre Kopie veraltet ist.
 */
class RenditionFileStripper
{
    /** Beginnt mit einem Punkt, damit ein spaeterer Lauf sie nicht fuer eine Fassung haelt. */
    private const string TEMPORARY_PREFIX = '.strip-';

    public function __construct(
        private readonly MetadataStripper $stripper,
    ) {
    }

    public function strip(string $file, bool $dryRun = false): RenditionFileResult
    {
        clearstatcache(true, $file);
        $before = @lstat($file);

        if (false === $before) {
            return new RenditionFileResult(RenditionFileStatus::Changed);
        }

        if (!is_file($file) || is_link($file)) {
            return self::failed('not a regular file');
        }

        $content = @file_get_contents($file);

        if (false === $content || \strlen($content) !== $before['size']) {
            return self::failed('not readable');
        }

        try {
            $stripped = $this->stripper->strip($content);

            if ($stripped->content === $content) {
                return new RenditionFileResult(RenditionFileStatus::Clean);
            }

            $this->assertSameImage($content, $stripped->content);
        } catch (UnreadableImageException $exception) {
            return self::failed($exception->getMessage());
        }

        $result = new RenditionFileResult(RenditionFileStatus::Stripped, $stripped->hadLocation, \strlen($content) - \strlen($stripped->content));

        return $dryRun ? $result : $this->replace($file, $before, $stripped->content, $result);
    }

    /**
     * @throws UnreadableImageException
     */
    private function assertSameImage(string $before, string $after): void
    {
        $formerSize = @getimagesizefromstring($before);
        $size = @getimagesizefromstring($after);

        if (false === $formerSize || false === $size || \array_slice($formerSize, 0, 3) !== \array_slice($size, 0, 3)) {
            throw new UnreadableImageException('image size could not be confirmed');
        }

        if ($this->stripper->strip($after)->content !== $after) {
            throw new UnreadableImageException('metadata left after stripping');
        }
    }

    /**
     * @param array<int|string, int> $before lstat() der gelesenen Datei
     */
    private function replace(string $file, array $before, string $content, RenditionFileResult $result): RenditionFileResult
    {
        $temporary = sprintf('%s/%s%s.tmp', \dirname($file), self::TEMPORARY_PREFIX, bin2hex(random_bytes(8)));

        try {
            if (!self::write($temporary, $content)) {
                return self::failed('temporary file could not be written');
            }

            if (!self::copyOwnership($temporary, $before)) {
                return self::failed('owner or permissions could not be kept');
            }

            if (@file_get_contents($temporary) !== $content) {
                return self::failed('temporary file differs from what was written');
            }

            // Inzwischen neu berechnet, ausgeblendet oder entfernt? Dann nicht zurueckholen.
            if (!self::isUnchanged($file, $before)) {
                return new RenditionFileResult(RenditionFileStatus::Changed);
            }

            return @rename($temporary, $file) ? $result : self::failed('file could not be replaced');
        } finally {
            if (file_exists($temporary)) {
                @unlink($temporary);
            }

            clearstatcache(true, $file);
        }
    }

    private static function write(string $file, string $content): bool
    {
        $handle = @fopen($file, 'xb');

        if (false === $handle) {
            return false;
        }

        // fsync: Nach einem Stromausfall soll unter dem Endnamen nie eine leere Datei liegen.
        $written = \strlen($content) === @fwrite($handle, $content) && fflush($handle) && fsync($handle);

        return fclose($handle) && $written;
    }

    /**
     * @param array<int|string, int> $wanted
     */
    private static function copyOwnership(string $file, array $wanted): bool
    {
        $current = lstat($file);

        if (false === $current) {
            return false;
        }

        if ($current['uid'] !== $wanted['uid']) {
            @chown($file, $wanted['uid']);
        }

        if ($current['gid'] !== $wanted['gid']) {
            @chgrp($file, $wanted['gid']);
        }

        // Nach dem Besitzerwechsel, der Rechte zuruecksetzen kann.
        @chmod($file, $wanted['mode'] & 07777);
        clearstatcache(true, $file);
        $current = lstat($file);

        return false !== $current
            && [$current['uid'], $current['gid'], $current['mode']] === [$wanted['uid'], $wanted['gid'], $wanted['mode']];
    }

    /**
     * @param array<int|string, int> $before
     */
    private static function isUnchanged(string $file, array $before): bool
    {
        clearstatcache(true, $file);
        $now = @lstat($file);

        return false !== $now
            && [$now['dev'], $now['ino'], $now['size'], $now['mtime']] === [$before['dev'], $before['ino'], $before['size'], $before['mtime']];
    }

    private static function failed(string $reason): RenditionFileResult
    {
        return new RenditionFileResult(RenditionFileStatus::Failed, reason: $reason);
    }
}
