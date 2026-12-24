<?php declare(strict_types=1);

namespace App\Controller\Ride;

use App\Controller\AbstractController;
use App\Criticalmass\Router\ObjectRouterInterface;
use App\Entity\Ride;
use App\Entity\RideEstimate;
use App\Entity\Subride;
use App\Entity\Track;
use App\Form\Type\RideDisableType;
use App\Repository\PhotoRepository;
use App\Repository\RideEstimateRepository;
use App\Repository\SocialNetworkProfileRepository;
use App\Repository\SubrideRepository;
use App\Repository\TrackRepository;
use Symfony\Component\HttpFoundation\Response;

class RideTabsController extends AbstractController
{
    public function renderPhotosTabAction(
        PhotoRepository $photoRepository,
        Ride $ride
    ): Response {
        // Wie Galerie und Einzelansicht: Fotos einer Tour mit eingeschraenktem
        // Fotozugriff nur fuer angemeldete Personen (F27).
        $photos = $ride->getRestrictedPhotoAccess() && !$this->getUser() ? [] : $photoRepository->findPhotosByRide($ride);

        return $this->render('RideTabs/GalleryTab.html.twig', [
            'ride' => $ride,
            'photos' => $photos,
            'dateTime' => new \DateTime(),
        ]);
    }

    /**
     * @param list<Track>|null $tracks bereits von RideController geladen, sonst wird hier abgefragt
     */
    public function renderTracksTabAction(
        TrackRepository $trackRepository,
        Ride $ride,
        ?array $tracks = null
    ): Response {
        $tracks ??= $trackRepository->findTracksByRide($ride);

        return $this->render('RideTabs/TracksTab.html.twig', [
            'ride' => $ride,
            'tracks' => $tracks,
            'dateTime' => new \DateTime()
        ]);
    }

    public function renderPostsTabAction(Ride $ride): Response
    {
        return $this->render('RideTabs/PostsTab.html.twig', [
            'ride' => $ride,
        ]);
    }

    /**
     * @param list<Subride>|null $subrides bereits von RideController geladen, sonst wird hier abgefragt
     */
    public function renderSubridesTabAction(
        Ride $ride,
        SubrideRepository $subrideRepository,
        ?array $subrides = null
    ): Response {
        $subrides ??= $subrideRepository->getSubridesForRide($ride);

        return $this->render('RideTabs/SubridesTab.html.twig', [
            'ride' => $ride,
            'subrides' => $subrides,
            'dateTime' => new \DateTime(),
        ]);
    }

    public function renderStatisticTabAction(Ride $ride): Response
    {
        return $this->render('RideTabs/StatisticTab.html.twig', [
            'ride' => $ride,
            'dateTime' => new \DateTime(),
        ]);
    }

    /**
     * @param list<RideEstimate>|null $estimates bereits von RideController geladen, sonst wird hier abgefragt
     */
    public function renderEstimatesTabAction(
        RideEstimateRepository $rideEstimateRepository,
        Ride $ride,
        ?array $estimates = null
    ): Response {
        $estimates ??= $rideEstimateRepository->findEstimatesByRide($ride);

        return $this->render('RideTabs/EstimatesTab.html.twig', [
            'ride' => $ride,
            'estimates' => $estimates,
        ]);
    }

    public function renderDetailsTabAction(
        SocialNetworkProfileRepository $socialNetworkProfileRepository,
        Ride $ride,
        ObjectRouterInterface $objectRouter
    ): Response {
        // Wetter, Treffpunkt und Schaetzformular liest DetailsTab.html.twig nicht; RideController
        // laedt sie fuer Ride.html.twig bereits selbst.
        // Das Formular zum Absagen sehen nur Angemeldete; sein CSRF-Token startete sonst bei jedem Gast
        // eine Sitzung (siehe Schaetzformular in RideController).
        $disableForm = $this->getUser()
            ? $this
                ->createForm(RideDisableType::class, $ride, [
                    'action' => $objectRouter->generate($ride, 'caldera_criticalmass_ride_disable'),
                ])
                ->createView()
            : null;

        return $this->render('RideTabs/DetailsTab.html.twig', [
            'ride' => $ride,
            'dateTime' => new \DateTime(),
            'socialNetworkProfiles' => $socialNetworkProfileRepository->findByRide($ride),
            'disableForm' => $disableForm
        ]);
    }
}
