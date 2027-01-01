<?php declare(strict_types=1);

namespace App\Criticalmass\Image\HiddenPhoto;

use App\Criticalmass\Image\Guard\ImageBombGuard;
use App\Criticalmass\Image\Guard\UnsafeImageException;
use App\Criticalmass\Imagine\DataLoader\ImageRejectedException;
use App\Criticalmass\Imagine\DataLoader\PhotoOrientationLoader;
use App\Criticalmass\Imagine\Rendition\RenditionBusyException;
use App\Criticalmass\Imagine\Rendition\RenditionGate;
use App\Entity\Photo;
use Liip\ImagineBundle\Binary\BinaryInterface;
use Liip\ImagineBundle\Binary\Loader\LoaderInterface;
use Liip\ImagineBundle\Exception\Binary\Loader\NotLoadableException;
use Liip\ImagineBundle\Imagine\Filter\FilterManager;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/**
 * Berechnet Galerie-Fassungen nicht oeffentlicher Fotos ausserhalb von
 * public/ (`<hidden>/media/cache/<filter>/<name>`), damit Eigentuemer,
 * Administratoren und — bei Touren mit eingeschraenktem Fotozugriff —
 * angemeldete Personen sie sehen koennen, ohne dass nginx sie jedem ausliefert.
 *
 * Gelesen wird am pruefenden Loader der Filter vorbei: Er laesst nicht
 * oeffentliche Fotos absichtlich nicht durch. Wer das Foto sehen darf,
 * entscheidet vorher PhotoViewAccess.
 */
class PrivatePhotoRenderer
{
    public const array FILTERS = ['gallery_photo_thumb', 'gallery_photo_standard', 'gallery_photo_large'];

    /** Ersatzfassungen fuer Fotos ohne Original, deren Cache die einzige Kopie ist. */
    private const array FALLBACKS = [
        'gallery_photo_thumb' => ['gallery_photo_standard', 'gallery_photo_large'],
        'gallery_photo_standard' => ['gallery_photo_large', 'gallery_photo_thumb'],
        'gallery_photo_large' => ['gallery_photo_standard', 'gallery_photo_thumb'],
    ];

    public function __construct(
        private readonly HiddenPhotoCache $hiddenPhotoCache,
        #[Autowire(service: PhotoOrientationLoader::class)]
        private readonly LoaderInterface $photoLoader,
        #[Autowire(service: 'liip_imagine.filter.manager', lazy: true)]
        private readonly FilterManager $filterManager,
        private readonly LoggerInterface $logger,
        private readonly RenditionGate $renditionGate,
        private readonly PrivateRenditionQuota $quota,
    ) {
    }

    /**
     * @throws HttpExceptionInterface 503 oder 429, wenn gerade nicht gerechnet werden darf und keine andere Fassung vorliegt
     */
    public function render(Photo $photo, string $filter): ?string
    {
        $refusal = null;
        $name = $photo->getImageName();

        if (null === $name || !in_array($filter, self::FILTERS, true)) {
            return null;
        }

        $target = $this->hiddenPhotoCache->privateRenditionPath($filter, $name);

        if (null === $target) {
            return null;
        }

        if (is_file($target)) {
            return $target;
        }

        try {
            // Wie bei den oeffentlichen Fassungen (Fund G2): Bildbomben nicht an
            // ImageMagick reichen, Fehlschlaege merken, parallel nur einmal rechnen.
            $stored = $this->renditionGate->render('private:' . $filter, $name, function () use ($name, $filter, $target): ?string {
                if (is_file($target)) {
                    return $target;
                }

                $binary = $this->photoLoader->find($name);
                $this->quota->consume();

                try {
                    ImageBombGuard::forRendering()->inspect($binary instanceof BinaryInterface ? $binary->getContent() : (string) $binary);
                } catch (UnsafeImageException $exception) {
                    throw new ImageRejectedException($exception->getMessage(), 0, $exception);
                }

                $filtered = $this->filterManager->applyFilter($binary, $filter);

                return $this->hiddenPhotoCache->storePrivateRendition($filter, $name, $filtered->getContent());
            }, client: $this->quota->clients());

            if (null !== $stored) {
                return $stored;
            }
        } catch (RenditionBusyException|TooManyRequestsHttpException $exception) {
            // Gerade kein Platz: Eine andere vorhandene Fassung zeigt das Bild trotzdem.
            $refusal = $exception;
        } catch (NotLoadableException) {
            // Kein Original mehr — eine andere private Fassung kann es ersetzen.
        } catch (\Throwable $exception) {
            $this->logger->error('Private photo rendition could not be rendered', ['photo' => $photo->getId(), 'filter' => $filter, 'exception' => $exception]);
        }

        foreach (self::FALLBACKS[$filter] as $fallback) {
            $candidate = $this->hiddenPhotoCache->privateRenditionPath($fallback, $name);

            if (null !== $candidate && is_file($candidate)) {
                return $candidate;
            }
        }

        if (null !== $refusal) {
            throw $refusal;
        }

        return null;
    }
}
