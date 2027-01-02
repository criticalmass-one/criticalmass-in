<?php declare(strict_types=1);

namespace App\Controller\City;

use App\Controller\AbstractController;
use App\Criticalmass\Embed\AnnouncementFormat;
use App\Criticalmass\Embed\MarkdownText;
use App\Criticalmass\Embed\RenderedImageCache;
use App\Criticalmass\Embed\RideAnnouncementImageRenderer;
use App\Criticalmass\Router\ObjectRouterInterface;
use App\Entity\City;
use App\Entity\Ride;
use App\Repository\RideRepository;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Terminbild und Widget einer Stadt zum Einbinden auf fremden Seiten.
 */
class CityEmbedController extends AbstractController
{
    private const int WIDGET_RIDES = 3;
    private const int IMAGE_MAX_AGE = 3600;

    #[Route('/{citySlug}/termin.png', name: 'caldera_criticalmass_city_embed_image', methods: ['GET'], priority: 100)]
    public function imageAction(
        Request $request,
        City $city,
        RideRepository $rideRepository,
        RideAnnouncementImageRenderer $renderer,
        RenderedImageCache $imageCache,
    ): Response {
        $format = AnnouncementFormat::tryFrom($request->query->getString('format', AnnouncementFormat::Banner->value));

        if (null === $format) {
            throw $this->createNotFoundException();
        }

        $ride = $rideRepository->findUpcomingEnabledRidesForCity($city, 1)[0] ?? null;

        $response = new Response();
        $response->setPublic();
        $response->setMaxAge(self::IMAGE_MAX_AGE);
        $etag = $this->imageEtag($city, $ride, $format);
        $response->setEtag($etag);

        if ($response->isNotModified($request)) {
            return $response;
        }

        $response->setContent($imageCache->get($request, 'termin-' . $etag, static fn (): string => $renderer->render($city, $ride, $format)));
        $response->headers->set('Content-Type', 'image/png');

        return $response;
    }

    #[Route('/{citySlug}/widget', name: 'caldera_criticalmass_city_embed_widget', defaults: ['_embeddable' => true], methods: ['GET'], priority: 100)]
    public function widgetAction(City $city, RideRepository $rideRepository): Response
    {
        $response = $this->render('City/Embed/widget.html.twig', [
            'city' => $city,
            'rides' => $rideRepository->findUpcomingEnabledRidesForCity($city, self::WIDGET_RIDES),
        ]);

        $response->setPublic();
        $response->setMaxAge(self::IMAGE_MAX_AGE);

        return $response;
    }

    #[Route('/{citySlug}/einbinden', name: 'caldera_criticalmass_city_embed', methods: ['GET'], priority: 100)]
    public function embedAction(City $city, ObjectRouterInterface $objectRouter): Response
    {
        $absolute = UrlGeneratorInterface::ABSOLUTE_URL;

        return $this->render('City/Embed/embed.html.twig', [
            'city' => $city,
            'cityTitleMarkdown' => MarkdownText::escape($city->getTitle() ?: 'Critical Mass ' . $city->getCity()),
            'cityUrl' => $objectRouter->generate($city, null, [], $absolute),
            'bannerUrl' => $objectRouter->generate($city, 'caldera_criticalmass_city_embed_image', ['format' => AnnouncementFormat::Banner->value], $absolute),
            'squareUrl' => $objectRouter->generate($city, 'caldera_criticalmass_city_embed_image', ['format' => AnnouncementFormat::Square->value], $absolute),
            'widgetUrl' => $objectRouter->generate($city, 'caldera_criticalmass_city_embed_widget', [], $absolute),
        ]);
    }

    private function imageEtag(City $city, ?Ride $ride, AnnouncementFormat $format): string
    {
        return md5(implode('|', [
            $format->value,
            $city->getId(),
            $city->getTitle(),
            $city->getTimezone(),
            $ride?->getId(),
            $ride?->getUpdatedAt()?->format('U'),
            $ride?->getDateTime()?->format('U'),
            $ride?->getLocation(),
        ]));
    }
}
