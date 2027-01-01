<?php declare(strict_types=1);

namespace App\Criticalmass\Imagine\DataLoader;

use App\Criticalmass\Image\Orientation\ImageOrientation;
use App\Entity\Photo;
use App\Repository\PhotoRepository;
use Liip\ImagineBundle\Binary\BinaryInterface;
use Liip\ImagineBundle\Binary\Loader\LoaderInterface;
use Liip\ImagineBundle\Model\Binary;

/**
 * Nimmt bearbeiteten Fotos die Drehkennung, bevor der Filter `upright` sie
 * liest: Das Drehen auf der Seite hat bis 12/2026 die Bildpunkte gedreht, die
 * Kennung der Kamera aber stehen lassen. Solche Fotos liegen laengst richtig.
 *
 * Die Datei selbst bleibt unveraendert.
 */
final class PhotoOrientationLoader implements LoaderInterface
{
    public function __construct(
        private readonly LoaderInterface $inner,
        private readonly PhotoRepository $photoRepository,
    ) {
    }

    /**
     * @param string $path
     */
    public function find($path)
    {
        $binary = $this->inner->find($path);

        if (!$this->isEdited(ltrim((string) $path, '/'))) {
            return $binary;
        }

        if (!$binary instanceof BinaryInterface) {
            return ImageOrientation::markJpegUpright((string) $binary);
        }

        return new Binary(ImageOrientation::markJpegUpright($binary->getContent()), $binary->getMimeType(), $binary->getFormat());
    }

    private function isEdited(string $name): bool
    {
        $photo = $this->photoRepository->findOneBy(['imageName' => $name]);

        return $photo instanceof Photo && $photo->isEdited();
    }
}
