<?php declare(strict_types=1);

namespace App\Controller\Ride;

use App\Controller\AbstractController;
use App\Criticalmass\Router\ObjectRouterInterface;
use App\Criticalmass\SeoPage\SeoPageInterface;
use App\Entity\Ride;
use App\Entity\RideEstimate;
use App\Entity\Weather;
use App\Form\Type\RideEstimateType;
use App\Repository\BlockedCityRepository;
use App\Repository\LocationRepository;
use App\Repository\ParticipationRepository;
use App\Repository\PhotoRepository;
use App\Repository\RideEstimateRepository;
use App\Repository\RideRepository;
use App\Repository\RideRouteRepository;
use App\Repository\SubrideRepository;
use App\Repository\TrackRepository;
use App\Repository\WeatherRepository;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class RideController extends AbstractController
{
    public function listAction(
        RideRepository $rideRepository
    ): Response {
        $ridesResult = $rideRepository->findRidesInInterval();

        $rides = [];

        /** @var Ride $ride */
        foreach ($ridesResult as $ride) {
            $rides[$ride->getDateTime()->format('Y-m-d')][] = $ride;
        }

        return $this->render('Ride/list.html.twig', [
            'rides' => $rides,
        ]);
    }

    #[Route(
        '/{citySlug}/{rideIdentifier}',
        name: 'caldera_criticalmass_ride_show',
        requirements: ['citySlug' => '(?!api$)[^/]+'],
        options: ['expose' => true],
        priority: -100
    )]
    public function showAction(
        BlockedCityRepository $blockedCityRepository,
        LocationRepository $locationRepository,
        ObjectRouterInterface $objectRouter,
        ParticipationRepository $participationRepository,
        SubrideRepository $subrideRepository,
        WeatherRepository $weatherRepository,
        TrackRepository $trackRepository,
        PhotoRepository $photoRepository,
        RideEstimateRepository $rideEstimateRepository,
        SeoPageInterface $seoPage,
        RideRouteRepository $rideRouteRepository,
        ?Ride $ride = null
    ): Response {
        if (!$ride) {
            return $this->redirectToRoute('caldera_criticalmass_calendar');
        }

        $blocked = $blockedCityRepository->findCurrentCityBlock($ride->getCity());

        if ($blocked) {
            return $this->render('Ride/blocked.html.twig', [
                'ride' => $ride,
                'blocked' => $blocked
            ]);
        }

        $seoPage
            ->setDescription('Informationen, Strecken und Fotos von der Critical Mass in ' . $ride->getCity()->getCity() . ($ride->getDateTime() ? ' am ' . $ride->getDateTime()->format('d.m.Y') : ''))
            ->setCanonicalForObject($ride);

        $featuredPhoto = $ride->getFeaturedPhoto();

        if ($ride->getImageName()) {
            $seoPage->setPreviewPhoto($ride);
        } elseif ($featuredPhoto && $featuredPhoto->isPubliclyVisible()) {
            $seoPage->setPreviewPhoto($featuredPhoto);
        }

        if ($ride->getSocialDescription()) {
            $seoPage->setDescription($ride->getSocialDescription());
        } elseif ($ride->getDescription()) {
            $seoPage->setDescription($ride->getDescription());
        }

        /** @var Weather $weather */
        $weather = $weatherRepository->findCurrentWeatherForRide($ride);

        if ($weather && $weather->getTemperatureEvening() !== null) {
            $weatherForecast = round($weather->getTemperatureEvening()) . ' °C, ' . $weather->getWeatherDescription();
        } else {
            $weatherForecast = null;
        }

        if ($this->getUser()) {
            $participation = $participationRepository->findParticipationForUserAndRide(
                $this->getUser(),
                $ride
            );
        } else {
            $participation = null;
        }

        // Gleiche Bedingung wie "pastRide and ride.enabled" in Ride.html.twig: Nur dann zeigt die Seite
        // die Zaehler und Reiter fuer Schaetzungen, Fotos und Tracks, sonst sparen wir uns die Abfragen.
        $now = new \DateTime();
        $showRideTabs = $now > $ride->getDateTime() && $ride->isEnabled();

        // Nur, wenn die Seite das Formular auch ausgibt: Sein CSRF-Token startet eine Sitzung, und die
        // soll ein Gast auf der Tourseite nicht bekommen.
        $estimateForm = $this->getUser() && $now > $ride->getDateTime()
            ? $this->createForm(RideEstimateType::class, new RideEstimate(), [
                'action' => $objectRouter->generate($ride, 'caldera_criticalmass_ride_addestimate'),
            ])->createView()
            : null;

        return $this->render('Ride/show.html.twig', [
            'city' => $ride->getCity(),
            'ride' => $ride,
            // tracks, estimates und subrides werden an die Reiter-Fragmente weitergereicht,
            // damit die Unteranfragen dieselben Abfragen nicht noch einmal ausfuehren
            'tracks' => $showRideTabs ? $trackRepository->findTracksByRide($ride) : [],
            'estimates' => $showRideTabs ? $rideEstimateRepository->findEstimatesByRide($ride) : [],
            'photoCount' => $showRideTabs ? $photoRepository->countDisplayedPhotosByRide($ride) : 0,
            'subrides' => $subrideRepository->getSubridesForRide($ride),
            'dateTime' => $now,
            'weatherForecast' => $weatherForecast,
            'participation' => $participation,
            'location' => $locationRepository->findLocationForRide($ride),
            'estimateForm' => $estimateForm,
            // Immer, nicht nur bei vergangenen Touren: Der Routenverlauf ist vor allem vor der Tour gefragt.
            // Bei abgesagter Tour gibt es keinen.
            'rideRoute' => $ride->isEnabled() ? $rideRouteRepository->findActiveForRide($ride) : null,
        ]);
    }
}
