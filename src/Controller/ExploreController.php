<?php declare(strict_types=1);

namespace App\Controller;

use App\Repository\CityRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class ExploreController extends AbstractController
{
    #[Route('/explore', name: 'caldera_criticalmass_explore', priority: 200)]
    public function indexAction(): Response
    {
        return $this->render('Explore/index.html.twig');
    }

    /** Die Staedte der Entdecken-Karte, bewusst ausserhalb von /api. */
    #[Route('/map/cities', name: 'caldera_criticalmass_explore_map_data', methods: ['GET'], priority: 280)]
    public function mapDataAction(CityRepository $cityRepository): JsonResponse
    {
        $cities = array_map(fn (array $city): array => [
            'title' => $city['title'],
            'latitude' => $city['latitude'],
            'longitude' => $city['longitude'],
            'url' => $this->generateUrl('caldera_criticalmass_city_show', ['citySlug' => $city['slug']]),
        ], $cityRepository->findForMap());

        return (new JsonResponse($cities, headers: ['X-Robots-Tag' => 'noindex']))->setPublic()->setMaxAge(120);
    }
}
