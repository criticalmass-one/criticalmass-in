<?php declare(strict_types=1);

namespace App\Criticalmass\Image\PhotoManipulator;

use App\Criticalmass\Image\PhotoManipulator\PhotoInterface\ManipulateablePhotoInterface;

interface PhotoManipulatorInterface
{
    public function open(ManipulateablePhotoInterface $photo): PhotoManipulatorInterface;
    public function save(): string;

    public function rotate(int $angle): PhotoManipulatorInterface;

    /**
     * Macht Flaechen unkenntlich. Die Koordinaten beziehen sich auf ein Bild
     * der Breite $displayWidth und werden auf das Original umgerechnet.
     *
     * @param array<mixed> $areaDataList Liste von {x, y, width, height}, siehe CensorAreaList
     *
     * @throws CensorAreaOutsideImageException wenn keine Flaeche im Bild liegt
     * @throws \InvalidArgumentException       bei unbrauchbarer Eingabe
     */
    public function censor(array $areaDataList, int $displayWidth): PhotoManipulatorInterface;
}
