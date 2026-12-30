<?php declare(strict_types=1);

namespace App\Controller\City;

use App\Controller\AbstractController;
use App\Criticalmass\RouteOverlay\CityRouteOverlayProvider;
use App\Criticalmass\YearReview\CityYearReviewBuilder;
use App\Entity\City;
use App\Form\Type\RouteOverlayFilterType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Alle Routen einer Stadt übereinander: Tracks und Critical-Maps-Gruppenrouten.
 */
class CityRouteOverlayController extends AbstractController
{
    #[Route('/{citySlug}/routen', name: 'caldera_criticalmass_city_route_overlay', methods: ['GET'], priority: 100)]
    public function showAction(Request $request, City $city, FormFactoryInterface $formFactory, CityYearReviewBuilder $yearReviewBuilder): Response
    {
        $form = $this->filterForm($request, $city, $formFactory, $yearReviewBuilder);
        [$year, $source] = $this->filter($form);

        return $this->render('City/RouteOverlay/show.html.twig', [
            'city' => $city,
            'form' => $form->createView(),
            'dataUrl' => $this->generateUrl('caldera_criticalmass_city_route_overlay_data', array_filter([
                'citySlug' => $city->getMainSlugString(),
                'jahr' => $year,
                'quelle' => $source,
            ])),
        ]);
    }

    #[Route('/{citySlug}/routen/daten', name: 'caldera_criticalmass_city_route_overlay_data', methods: ['GET'], priority: 100)]
    public function dataAction(
        Request $request,
        City $city,
        FormFactoryInterface $formFactory,
        CityYearReviewBuilder $yearReviewBuilder,
        CityRouteOverlayProvider $provider,
    ): JsonResponse {
        $form = $this->filterForm($request, $city, $formFactory, $yearReviewBuilder);

        if ($form->isSubmitted() && !$form->isValid()) {
            return new JsonResponse(['error' => 'Ungültiger Filter'], Response::HTTP_BAD_REQUEST);
        }

        [$year, $source] = $this->filter($form);
        $sources = RouteOverlayFilterType::ALL_SOURCES === $source
            ? [CityRouteOverlayProvider::SOURCE_TRACKS, CityRouteOverlayProvider::SOURCE_CRITICAL_MAPS]
            : [$source];

        $response = new JsonResponse(['lines' => $provider->lines($city, $year, $sources)]);
        // Jede Verwendung fragt nach: Ein zurueckgezogener Track verschwindet so aus
        // Browsern und Proxys, sobald ihn der Zwischenspeicher der Anwendung vergisst.
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-cache');
        $response->setEtag(hash('xxh128', (string) $response->getContent()));
        $response->isNotModified($request);

        return $response;
    }

    private function filterForm(Request $request, City $city, FormFactoryInterface $formFactory, CityYearReviewBuilder $yearReviewBuilder): FormInterface
    {
        $form = $formFactory->createNamed('', RouteOverlayFilterType::class, ['quelle' => RouteOverlayFilterType::ALL_SOURCES], [
            'years' => array_reverse($yearReviewBuilder->yearsWithRides($city)),
        ]);

        $form->handleRequest($request);

        return $form;
    }

    /**
     * @return array{?int, string}
     */
    private function filter(FormInterface $form): array
    {
        if ($form->isSubmitted() && !$form->isValid()) {
            return [null, RouteOverlayFilterType::ALL_SOURCES];
        }

        $data = $form->getData();

        return [
            isset($data['jahr']) ? (int) $data['jahr'] : null,
            (string) ($data['quelle'] ?? RouteOverlayFilterType::ALL_SOURCES),
        ];
    }
}
