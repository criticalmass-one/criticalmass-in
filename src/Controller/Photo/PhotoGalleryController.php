<?php declare(strict_types=1);

namespace App\Controller\Photo;

use App\Controller\AbstractController;
use App\Criticalmass\Util\PageNumber;
use App\Entity\City;
use App\Entity\Photo;
use App\Entity\Ride;
use App\Repository\PhotoRepository;
use Flagception\Bundle\FlagceptionBundle\Attribute\Feature;
use Knp\Component\Pager\PaginatorInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Feature('photos')]
class PhotoGalleryController extends AbstractController
{
    #[Route(
        '/{citySlug}/{rideIdentifier}/listphotos',
        name: 'caldera_criticalmass_photo_ride_list',
        priority: 170
    )]
    public function galleryAction(
        Request $request,
        PaginatorInterface $paginator,
        PhotoRepository $photoRepository,
        Ride $ride
    ): Response {
        if ($ride && $ride->getRestrictedPhotoAccess() && !$this->getUser()) {
            throw $this->createAccessDeniedException();
        }

        $query = $photoRepository->buildQueryPhotosByRide($ride);

        $pagination = $paginator->paginate(
            $query,
            PageNumber::fromRequest($request),
            32
        );

        return $this->render('PhotoGallery/gallery_list.html.twig', [
            'ride' => $ride,
            'pagination' => $pagination,
            'postCounts' => $photoRepository->countPostsByPhotos($pagination->getItems()),
        ]);
    }

    #[Feature('photos')]
    #[IsGranted('ROLE_USER')]
    public function userlistAction(
        PhotoRepository $photoRepository,
        ?UserInterface $user = null
    ): Response {
        $result = $photoRepository->findRidesWithPhotoCounterByUser($user);

        return $this->render('PhotoGallery/user_list.html.twig', [
            'result' => $result,
        ]);
    }

    #[Route(
        '/city/gallery',
        name: 'caldera_criticalmass_photo_examplegallery',
        priority: 170
    )]
    public function examplegalleryAction(
        PhotoRepository $photoRepository
    ): Response {
        $photos = $photoRepository->findSomePhotos(32);

        $cityList = [];

        /** @var Photo $photo */
        foreach ($photos as $photo) {
            if (null === $photo->getRide()) {
                continue;
            }

            /** @var City $city */
            $city = $photo->getRide()->getCity();
            $citySlug = $city->getSlug();

            $cityList[$citySlug] = $city;
        }

        shuffle($cityList);

        return $this->render('PhotoGallery/example_gallery.html.twig', [
            'photos' => $photos,
            'cities' => $cityList,
        ]);
    }
}
