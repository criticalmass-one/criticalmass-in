<?php declare(strict_types=1);

namespace App\Criticalmass\Image\Filter;

use App\Criticalmass\Image\Orientation\ImageOrientation;
use Imagine\Image\ImageInterface;
use Liip\ImagineBundle\Imagine\Filter\Loader\LoaderInterface;

/**
 * Dreht ein Foto nach seiner Kamerakennung. Steht in den Filtern vor dem
 * Verkleinern, das die Kennung verwirft.
 *
 * Nicht Liips `auto_rotate`: Der laesst die Kennung stehen, und kleine
 * Originale, die nicht verkleinert werden, drehte der Browser dann ein zweites Mal.
 */
class UprightFilter implements LoaderInterface
{
    /**
     * @param array<string, mixed> $options
     */
    public function load(ImageInterface $image, array $options = []): ImageInterface
    {
        ImageOrientation::apply($image);

        return $image;
    }
}
