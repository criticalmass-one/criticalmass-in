<?php declare(strict_types=1);

namespace App\Controller;

use App\Criticalmass\City\NewCityCheck;
use App\Entity\Region;
use App\Repository\CityRepository;
use App\Repository\RegionRepository;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

class RegionController extends AbstractController
{
    #[Route('/world', name: 'caldera_criticalmass_region_world', priority: 140)]
    #[Route('/world/{slug1}', name: 'caldera_criticalmass_region_world_region_1', priority: 140)]
    #[Route('/world/{slug1}/{slug2}', name: 'caldera_criticalmass_region_world_region_2', priority: 140)]
    #[Route('/world/{slug1}/{slug2}/{slug3}', name: 'caldera_criticalmass_region_world_region_3', priority: 140)]
    public function indexAction(
        CityRepository $cityRepository,
        RegionRepository $regionRepository,
        NewCityCheck $newCityCheck,
        ?string $slug1 = null,
        ?string $slug2 = null,
        ?string $slug3 = null
    ): Response {
        $region = null;

        if ($slug1 && $slug2 && $slug3) {
            $region = $regionRepository->findOneBySlugWithParents($slug3, $slug2);
        } elseif ($slug1 && $slug2) {
            $region = $regionRepository->findOneBySlugWithParents($slug2, $slug1);
        } elseif ($slug1) {
            $region = $regionRepository->findOneBySlugWithParents($slug1);
        } else {
            $region = $regionRepository->find(1);
        }

        if (null === $region) {
            throw new NotFoundHttpException();
        }

        $cities = $cityRepository->findCitiesOfRegion($region);
        $regions = $regionRepository->findByParentRegion($region);

        $cityCounter = [];

        foreach ($regions as $region2) {
            $cityCounter[$region2->getId()] = 0;
        }

        // Eine gruppierte Abfrage statt eines COUNT je Unterregion: jede Zeile nennt
        // die Regionskette einer Stadtgruppe und zaehlt fuer jede Region darin.
        $hasChildrenCities = false;
        $childrenCityCount = 0;

        foreach ($cityRepository->countEnabledCitiesByRegionChain() as $row) {
            foreach ([$row['region1Id'], $row['region2Id'], $row['region3Id']] as $chainRegionId) {
                if (null === $chainRegionId) {
                    continue;
                }

                $chainRegionId = (int) $chainRegionId;

                if (array_key_exists($chainRegionId, $cityCounter)) {
                    $cityCounter[$chainRegionId] += (int) $row['cityCount'];
                }

                if ($chainRegionId === $region->getId()) {
                    $hasChildrenCities = true;
                    $childrenCityCount += (int) $row['cityCount'];
                }
            }
        }

        // Die Welt selbst steht in keiner Regionskette, sie umfasst alle Kontinente.
        if ($region->isWorld()) {
            $childrenCityCount = array_sum($cityCounter);
        }

        return $this->render('Region/index.html.twig', [
            'region' => $region,
            'regions' => $regions,
            'cities' => $cities,
            'cityCounter' => $cityCounter,
            'hasChildrenCities' => $hasChildrenCities,
            // Read by v2/Region/index.html.twig only
            'childrenCityCount' => $childrenCityCount,
            'acceptsCities' => $newCityCheck->acceptsCities($region),
        ]);
    }

    /** Die Marker der Regionskarte, bewusst ausserhalb von /api: Sie hat kein Popup, also nur Orte. */
    #[Route('/map/regions/{regionSlug}', name: 'caldera_criticalmass_region_map_data', methods: ['GET'], priority: 280)]
    public function mapDataAction(
        #[MapEntity(mapping: ['regionSlug' => 'slug'])] Region $region,
        CityRepository $cityRepository,
    ): JsonResponse {
        $positions = array_map(static fn (array $city): array => [
            'latitude' => $city['latitude'],
            'longitude' => $city['longitude'],
        ], $cityRepository->findForMap($region));

        return (new JsonResponse($positions, headers: ['X-Robots-Tag' => 'noindex']))->setPublic()->setMaxAge(120);
    }
}
