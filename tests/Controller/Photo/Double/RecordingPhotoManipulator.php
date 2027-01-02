<?php declare(strict_types=1);

namespace Tests\Controller\Photo\Double;

use App\Criticalmass\Image\PhotoManipulator\CensorAreaOutsideImageException;
use App\Criticalmass\Image\PhotoManipulator\PhotoInterface\ManipulateablePhotoInterface;
use App\Criticalmass\Image\PhotoManipulator\PhotoManipulatorInterface;

/**
 * Merkt sich, was den Manipulator erreicht — ohne Bilddatei und ohne Bildtreiber.
 */
final class RecordingPhotoManipulator implements PhotoManipulatorInterface
{
    /** @var list<array{areas: array<mixed>, width: int, height: ?int}> */
    public array $censorCalls = [];

    /** @var list<int> */
    public array $rotateCalls = [];

    public int $saved = 0;

    public bool $areasOutsideImage = false;

    /** @var (\Closure(ManipulateablePhotoInterface): void)|null was eine Anfrage davor am Foto geaendert hat */
    public ?\Closure $onOpen = null;

    public function open(ManipulateablePhotoInterface $photo): PhotoManipulatorInterface
    {
        if (null !== $this->onOpen) {
            ($this->onOpen)($photo);
        }

        return $this;
    }

    public function close(): void
    {
    }

    public function save(): string
    {
        ++$this->saved;

        return 'edited.jpg';
    }

    public function rotate(int $angle): PhotoManipulatorInterface
    {
        $this->rotateCalls[] = $angle;

        return $this;
    }

    public function censor(array $areaDataList, int $displayWidth, ?int $displayHeight = null): PhotoManipulatorInterface
    {
        if ($this->areasOutsideImage) {
            throw new CensorAreaOutsideImageException();
        }

        $this->censorCalls[] = ['areas' => $areaDataList, 'width' => $displayWidth, 'height' => $displayHeight];

        return $this;
    }
}
