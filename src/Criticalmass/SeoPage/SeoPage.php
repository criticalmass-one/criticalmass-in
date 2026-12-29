<?php declare(strict_types=1);

namespace App\Criticalmass\SeoPage;

use App\Entity\City;
use App\Entity\Photo;
use App\Entity\Ride;
use App\EntityInterface\PhotoInterface;
use App\EntityInterface\RouteableInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface as SymfonyUrlGeneratorInterface;

class SeoPage extends AbstractSeoPage
{
    public function setTitle(string $title): SeoPageInterface
    {
        $this->pageMetadata
            ->setTitle($title)
            ->addMeta('property', 'og:title', $title);

        return $this;
    }

    public function setDescription(string $description): SeoPageInterface
    {
        $this->pageMetadata
            ->addMeta('name', 'description', $description)
            ->addMeta('property', 'og:description', $description);

        return $this;
    }

    /**
     * Vorschaubild fuer Facebook/Twitter. Die Liip-Filter laden nur aus dem
     * Speicher ihres Loaders (GuardedImageLoader), deshalb je Quelle eigene
     * Filter. Fotos nehmen die Galeriefassung: dieselbe Groesse, mit
     * Wasserzeichen, und fuer Fotos ohne Original oft die einzige Fassung.
     */
    private const array PREVIEW_FILTERS = [
        Ride::class => ['facebook_preview_image', 'twitter_summary_large_image'],
        City::class => ['city_facebook_preview_image', 'city_twitter_summary_large_image'],
        Photo::class => ['gallery_photo_standard', 'gallery_photo_standard'],
    ];

    public function setPreviewPhoto(PhotoInterface $object): SeoPageInterface
    {
        if (!$object->getImageName()) {
            return $this;
        }

        $filters = self::previewFilters($object);

        if (null === $filters) {
            return $this;
        }

        // Nicht oeffentliche Fotos rendert der Loader nicht; ihr Vorschaubild
        // waere ein 404 und ueber /media/cache ohnehin nicht zu zeigen.
        if ($object instanceof Photo && !$object->isPubliclyVisible()) {
            return $this;
        }

        $imageFilename = $this->uploaderHelper->asset($object, 'imageFile');

        if (null === $imageFilename) {
            return $this;
        }

        [$facebookFilter, $twitterFilter] = $filters;

        $facebookPreviewPath = $this->cacheManager->getBrowserPath($imageFilename, $facebookFilter);
        $twitterPreviewPath = $this->cacheManager->getBrowserPath($imageFilename, $twitterFilter);

        $this->pageMetadata
            ->addMeta('property', 'og:image', $facebookPreviewPath)
            ->addMeta('name', 'twitter:image', $twitterPreviewPath)
            ->addMeta('name', 'twitter:card', 'summary_large_image');

        return $this;
    }

    /**
     * @return array{string, string}|null
     */
    private static function previewFilters(PhotoInterface $object): ?array
    {
        // Die Meta-Angaben liest jeder Gast mit, also gilt die Verpixelung fuer Gaeste auch hier.
        if ($object instanceof Photo && $object->getUser()?->getBlurGalleries()) {
            return ['gallery_photo_blurred', 'gallery_photo_blurred'];
        }

        foreach (self::PREVIEW_FILTERS as $class => $filters) {
            if ($object instanceof $class) {
                return $filters;
            }
        }

        return null;
    }

    public function setCanonicalLink(string $link): SeoPageInterface
    {
        $this->pageMetadata
            ->setLinkCanonical($link)
            ->addMeta('property', 'og:url', $link);

        return $this;
    }

    public function setCanonicalForObject(RouteableInterface $object): SeoPageInterface
    {
        $url = $this->objectRouter->generate($object, null, [], SymfonyUrlGeneratorInterface::ABSOLUTE_URL);

        $this->setCanonicalLink($url);

        return $this;
    }
}
