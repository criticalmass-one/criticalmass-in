<?php declare(strict_types=1);

namespace App\Twig\Extension;

use App\Entity\Photo;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;
use Vich\UploaderBundle\Templating\Helper\UploaderHelper;

/**
 * `photo_image_url(photo, filter)` statt `vich_uploader_asset(photo)|imagine_filter(filter)`.
 *
 * Oeffentliche Fotos gehen wie bisher ueber Liip (`/media/cache/...`, von
 * nginx direkt ausgeliefert). Fuer alle anderen — deaktiviert, geloescht,
 * Tour mit eingeschraenktem Fotozugriff — zeigt die Adresse auf die private
 * Bildroute, die erst die Berechtigung prueft. Sonst legte schon das Anzeigen
 * der Vorschau in der Fotoverwaltung eine oeffentliche Fassung an.
 */
class PhotoImageTwigExtension extends AbstractExtension
{
    private const array PRIVATE_FILTER = [
        'gallery_photo_thumb' => 'gallery_photo_thumb',
        'gallery_photo_standard' => 'gallery_photo_standard',
        'gallery_photo_large' => 'gallery_photo_large',
        'gallery_photo_blurred' => 'gallery_photo_standard',
    ];

    public function __construct(
        private readonly UploaderHelper $uploaderHelper,
        private readonly CacheManager $cacheManager,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('photo_image_url', $this->photoImageUrl(...)),
        ];
    }

    public function photoImageUrl(Photo $photo, string $filter): string
    {
        if (!$photo->isPubliclyVisible()) {
            return $this->urlGenerator->generate('caldera_criticalmass_photo_private_image', [
                'id' => $photo->getId(),
                'filter' => self::PRIVATE_FILTER[$filter] ?? 'gallery_photo_standard',
            ]);
        }

        return $this->cacheManager->getBrowserPath((string) $this->uploaderHelper->asset($photo, 'imageFile'), $filter);
    }
}
