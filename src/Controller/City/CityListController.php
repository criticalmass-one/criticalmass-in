<?php declare(strict_types=1);

namespace App\Controller\City;

use App\Controller\AbstractController;
use App\Criticalmass\SeoPage\SeoPageInterface;
use App\Model\CityListModel;
use App\Repository\CityRepository;
use App\Repository\CityCycleRepository;
use App\Repository\RideRepository;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class CityListController extends AbstractController
{
    #[Route('/citylist', name: 'caldera_criticalmass_city_list', priority: 125)]
    public function listAction(
        SeoPageInterface $seoPage,
        CityRepository $cityRepository,
        RideRepository $rideRepository,
        CityCycleRepository $cityCycleRepository,
    ): Response {
        $seoPage->setDescription('Liste mit vielen weltweiten Critical-Mass-Radtouren.');

        $now = new \DateTime();
        $cityList = [];
        $inactiveCityList = [];

        // Eingeschlafene Staedte bleiben erreichbar, stehen aber nicht mehr
        // gleichrangig neben denen, in denen gefahren wird.
        // Je Stadt einzeln gefragt waren das bei gut 700 Staedten ueber 2.000
        // Abfragen und zwei Sekunden Antwortzeit; jetzt sind es vier. Die
        // Staedte zuerst, damit Touren und Zyklen auf geladene Staedte zeigen.
        $cities = $cityRepository->findEnabledCitiesWithMainSlug();
        $currentRides = $rideRepository->findCurrentRidesIndexedByCityId();
        $cycles = $cityCycleRepository->findValidIndexedByCityId($now);
        $rideCounts = $rideRepository->countRidesIndexedByCityId();

        foreach ($cities as $city) {
            $cityId = $city->getId();

            $model = new CityListModel(
                $city,
                $currentRides[$cityId] ?? null,
                $cycles[$cityId] ?? [],
                $rideCounts[$cityId] ?? 0,
            );

            if ($city->isInactive()) {
                $inactiveCityList[] = $model;
            } else {
                $cityList[] = $model;
            }
        }

        return $this->render('CityList/list.html.twig', [
            'cityList' => $cityList,
            'inactiveCityList' => $inactiveCityList,
        ]);
    }
}
