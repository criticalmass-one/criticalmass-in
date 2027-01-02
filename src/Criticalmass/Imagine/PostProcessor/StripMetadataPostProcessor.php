<?php declare(strict_types=1);

namespace App\Criticalmass\Imagine\PostProcessor;

use App\Criticalmass\Image\Metadata\MetadataStripper;
use App\Criticalmass\Image\Metadata\UnreadableImageException;
use App\Criticalmass\Imagine\DataLoader\ImageRejectedException;
use Liip\ImagineBundle\Binary\BinaryInterface;
use Liip\ImagineBundle\Imagine\Filter\PostProcessor\PostProcessorInterface;
use Liip\ImagineBundle\Model\Binary;

/**
 * Letzter Schritt jeder Fassung: Sie verlaesst Liip ohne Metadaten.
 *
 * Das gilt unabhaengig davon, was die Filter mit dem Bild tun.
 *
 * Eingetragen fuer alle Filter ueber default_filter_set_settings in
 * liip_imagine.yaml, unter dem Klassennamen. Es gilt also auch fuer die
 * privaten Fassungen (PrivatePhotoRenderer), die beim Einblenden eines Fotos
 * ins oeffentliche Verzeichnis wandern.
 */
final class StripMetadataPostProcessor implements PostProcessorInterface
{
    public function __construct(
        private readonly MetadataStripper $stripper,
    ) {
    }

    public function process(BinaryInterface $binary, array $options = []): BinaryInterface
    {
        try {
            $content = $this->stripper->strip((string) $binary->getContent())->content;
        } catch (UnreadableImageException $exception) {
            // Lieber keine Fassung als eine ungeprueft veroeffentlichte.
            throw new ImageRejectedException(sprintf('The rendition could not be stripped of metadata: %s', $exception->getMessage()), 0, $exception);
        }

        return new Binary($content, $binary->getMimeType(), $binary->getFormat());
    }
}
