<?php declare(strict_types=1);

namespace App\Criticalmass\Imagine\Rendition;

use App\Criticalmass\RateLimit\ClientNetwork;
use App\Entity\Photo;
use App\Repository\PhotoRepository;
use Liip\ImagineBundle\Exception\Binary\Loader\NotLoadableException;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Entscheidet, welche noch nicht vorhandene Bildfassung ein Besucher ueber die
 * Resolve-Route berechnen lassen darf, und zaehlt diese Erstberechnungen je
 * Client-Netz.
 *
 * Gefragt wird nur, wenn die Fassung fehlt (siehe GuardedFilterService): Eine
 * vorhandene Fassung bekommt jeder ohne Zaehlen und ohne Warten, auch wenn ihr
 * Filter hier gesperrt ist. Fuer rund 1.000 Fotos ist sie die einzige Kopie.
 *
 * Auf der Konsole (criticalmass:photos:prepare) gibt es keinen Besucher, dort
 * gilt nichts davon.
 */
class VisitorRenditionGuard
{
    /**
     * Filter, deren Adresse keine Seite ausgibt. Ihre Fassungen entstehen beim
     * Bearbeiten eines Fotos oder auf der Konsole. Wer einen davon in einem
     * Template verwendet, nimmt ihn hier heraus — VisitorRenditionGuardTest
     * erinnert daran.
     */
    public const array UNLINKED_FILTERS = ['gallery_photo_large', 'user_profile_photo_timelapse', 'ride_image_wide'];

    private const string GALLERY_FILTER_PREFIX = 'gallery_photo_';

    private const int MAX_CANDIDATES = 5;

    public function __construct(
        private readonly RequestStack $requestStack,
        #[Target]
        private readonly RateLimiterFactoryInterface $imageRenditionLimiter,
        private readonly PhotoRepository $photoRepository,
    ) {
    }

    /**
     * @throws NotLoadableException         wenn keine Seite diese Fassung verlinkt
     * @throws TooManyRequestsHttpException wenn das Client-Netz zu viele Fassungen berechnen laesst
     */
    public function assertMayRender(string $filter, string $path, ?string $resolver = null): void
    {
        $request = $this->requestStack->getMainRequest();

        if (null === $request) {
            return;
        }

        // Keine Adresse der Seite nennt einen anderen Ablageort.
        if (null !== $resolver || !$this->isLinked($filter, ltrim($path, '/'))) {
            throw new NotLoadableException(sprintf('Rendition "%s" of "%s" is not offered.', $filter, $path));
        }

        $limit = $this->imageRenditionLimiter->create(ClientNetwork::of($request))->consume();

        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()), 'Zu viele neue Bildfassungen in kurzer Zeit.');
        }
    }

    /**
     * @return string|null null auf der Konsole
     */
    public function clientNetwork(): ?string
    {
        $request = $this->requestStack->getMainRequest();

        return null === $request ? null : ClientNetwork::of($request);
    }

    private function isLinked(string $filter, string $name): bool
    {
        if (in_array($filter, self::UNLINKED_FILTERS, true)) {
            return false;
        }

        if (!str_starts_with($filter, self::GALLERY_FILTER_PREFIX)) {
            return true;
        }

        /** @var list<Photo> $photos */
        $photos = $this->photoRepository->findBy(['imageName' => $name], null, self::MAX_CANDIDATES);

        // Die verschwommene Fassung gibt es nur, wo Gaeste sie sehen; dort
        // gibt es dafuer keine andere oeffentliche.
        if (Photo::BLURRED_FILTER === $filter) {
            return array_any($photos, static fn (Photo $photo): bool => $photo->isBlurredForGuests());
        }

        return [] === $photos || array_any($photos, static fn (Photo $photo): bool => !$photo->isBlurredForGuests());
    }
}
