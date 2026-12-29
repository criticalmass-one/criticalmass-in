<?php declare(strict_types=1);

namespace Tests\Controller\Photo\Double;

use App\Criticalmass\Image\PhotoManipulator\PhotoInterface\ManipulateablePhotoInterface;
use App\Criticalmass\Image\PhotoManipulator\Storage\PhotoStorageInterface;
use Imagine\Image\ImageInterface;

/**
 * Die Fixture-Fotos haben keine Bilddateien. Dieser Speicher behauptet, sie
 * seien da — ausser fuer die Namen in $missing —, ohne das Dateisystem zu beruehren.
 */
final class FakePhotoStorage implements PhotoStorageInterface
{
    /** @var list<string> */
    public array $missing = [];

    public function exists(ManipulateablePhotoInterface $photo): bool
    {
        return !\in_array($photo->getImageName(), $this->missing, true);
    }

    public function open(ManipulateablePhotoInterface $photo): ImageInterface
    {
        throw new \LogicException('The fake storage holds no images.');
    }

    public function save(ManipulateablePhotoInterface $photo, ImageInterface $image): string
    {
        throw new \LogicException('The fake storage holds no images.');
    }
}
