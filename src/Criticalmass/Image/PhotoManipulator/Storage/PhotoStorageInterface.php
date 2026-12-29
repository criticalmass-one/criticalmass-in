<?php declare(strict_types=1);

namespace App\Criticalmass\Image\PhotoManipulator\Storage;

use App\Criticalmass\Image\PhotoManipulator\PhotoInterface\ManipulateablePhotoInterface;
use Imagine\Image\ImageInterface;

interface PhotoStorageInterface
{
    /**
     * Liegt die Bilddatei des Fotos im Speicher? Fuer einen Teil des Bestands
     * gibt es nur noch Bildfassungen, kein Original — solche Fotos lassen sich
     * nicht bearbeiten.
     */
    public function exists(ManipulateablePhotoInterface $photo): bool;

    public function open(ManipulateablePhotoInterface $photo): ImageInterface;

    /**
     * Schreibt das bearbeitete Bild unter einem neuen Dateinamen und gibt ihn zurueck.
     */
    public function save(ManipulateablePhotoInterface $photo, ImageInterface $image): string;
}
