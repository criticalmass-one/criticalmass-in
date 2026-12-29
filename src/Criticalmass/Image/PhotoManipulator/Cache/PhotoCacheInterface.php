<?php declare(strict_types=1);

namespace App\Criticalmass\Image\PhotoManipulator\Cache;

use App\Criticalmass\Image\PhotoManipulator\PhotoInterface\ManipulateablePhotoInterface;

interface PhotoCacheInterface
{
    public function recachePhoto(ManipulateablePhotoInterface $photo): PhotoCacheInterface;
    public function clearImageCache(ManipulateablePhotoInterface $photo): PhotoCacheInterface;

    /**
     * Entfernt alle Liip-Fassungen eines Pfades, unabhaengig davon, welcher
     * Datensatz ihn heute traegt — etwa den bisherigen Namen eines Fotos, der
     * gerade zur Sicherung geworden ist.
     */
    public function clearCachedPath(string $path): PhotoCacheInterface;

    /**
     * Wie clearCachedPath(), aber ohne Ausnahme: Laesst sich eine Fassung
     * nicht loeschen, werden trotzdem alle uebrigen bearbeitet, und was
     * liegen bleibt, wandert ins private Verzeichnis. Fuer den Zeitpunkt, an
     * dem der Datensatz den Pfad schon nicht mehr traegt.
     */
    public function removeStaleRenditions(string $path): PhotoCacheInterface;

    /**
     * Entfernt die privaten Fassungen (ausserhalb von public/) eines Pfades,
     * dessen Datei gerade geloescht wird.
     */
    public function clearPrivateRenditions(string $path): PhotoCacheInterface;
}
