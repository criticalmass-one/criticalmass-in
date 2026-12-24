<?php declare(strict_types=1);

namespace App\Criticalmass\Image\PhotoManipulator;

use Imagine\Image\Box;
use Imagine\Image\BoxInterface;
use Imagine\Image\ImageInterface;
use Imagine\Image\Point;
use Imagine\Image\PointInterface;

class PhotoManipulator extends AbstractPhotoManipulator
{
    public function rotate(int $angle): PhotoManipulatorInterface
    {
        $this->image->rotate($angle);

        return $this;
    }

    public function censor(array $areaDataList, int $displayWidth): PhotoManipulatorInterface
    {
        $areas = CensorAreaList::parse($areaDataList, $displayWidth);

        if (null === $areas) {
            throw new \InvalidArgumentException('Invalid censor areas.');
        }

        $imageSize = $this->image->getSize();
        $factor = $imageSize->getWidth() / $displayWidth;

        foreach ($areas as $area) {
            $x = (int) ($area['x'] * $factor);
            $y = (int) ($area['y'] * $factor);

            // Auf das Bild zuschneiden: Ein Bereich ueber den Rand hinaus liess crop() scheitern.
            $width = min((int) ($area['width'] * $factor), $imageSize->getWidth() - $x);
            $height = min((int) ($area['height'] * $factor), $imageSize->getHeight() - $y);

            if (0 >= $width || 0 >= $height) {
                continue;
            }

            $this->applyBlurArea(new Point($x, $y), new Box($width, $height));
        }

        return $this;
    }

    protected function applyBlurArea(PointInterface $topLeftPoint, BoxInterface $dimension): void
    {
        $blurImage = $this->image->copy();

        $pixelateDimension = $dimension->scale(0.025);

        $blurImage
            ->crop($topLeftPoint, $dimension)
            ->resize($pixelateDimension, ImageInterface::FILTER_CUBIC)
            ->resize($dimension, ImageInterface::FILTER_CUBIC)
        ;

        $this->image->paste($blurImage, $topLeftPoint);
    }
}
