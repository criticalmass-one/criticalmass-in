<?php declare(strict_types=1);

namespace App\Controller\Photo;

use App\Controller\AbstractController;
use App\Criticalmass\Image\ExifWrapper\ExifWrapperInterface;
use App\Criticalmass\SeoPage\SeoPageInterface;
use App\Entity\Photo;
use App\Entity\Track;
use App\Repository\PhotoRepository;
use App\Repository\TrackRepository;
use Flagception\Bundle\FlagceptionBundle\Attribute\Feature;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Feature('photos')]
class PhotoController extends AbstractController
{
    #[Route('/{citySlug}/{rideIdentifier}/photo/{id}', requirements: ['id' => '\d+'], name: 'caldera_criticalmass_photo_show_ride', priority: 170)]
    #[Route('/photo/{id}', requirements: ['id' => '\d+'], name: 'caldera_criticalmass_photo_show', options: ['expose' => true], priority: 170)]
    public function showAction(
        SeoPageInterface $seoPage,
        TrackRepository $trackRepository,
        ExifWrapperInterface $exifWrapper,
        // Stadt, Tour und Person gleich mitladen, die Seite braucht alle drei.
        #[MapEntity(expr: 'repository.findOneForShow(id)')]
        Photo $photo
    ): Response {
        // Gelöschte und deaktivierte Fotos sehen nur Administratoren, mit Hinweis.
        $hidden = !$photo->isEnabled() || $photo->isDeleted();

        if ($hidden && !$this->isGranted('ROLE_ADMIN')) {
            throw $this->createAccessDeniedException();
        }

        $city = $photo->getCity();
        $ride = $photo->getRide();
        $track = null;

        if ($ride && $ride->getRestrictedPhotoAccess() && !$this->getUser()) {
            throw $this->createAccessDeniedException();
        }

        if ($ride && $photo->getUser()) {
            /** @var Track $track */
            $track = $trackRepository->findByUserAndRide($ride, $photo->getUser());
        }

        if (!$hidden) {
            $this->setSeoMetaDetails($seoPage, $photo);
        }

        $response = $this->render('Photo/show.html.twig', [
            'photo' => $photo,
            'city' => $city,
            'ride' => $ride,
            'track' => $track,
            'hidden' => $hidden,
        ]);

        if ($hidden) {
            $response->setPrivate();
            $response->headers->set('X-Robots-Tag', 'noindex');
        }

        return $response;
    }

    #[Route('/{citySlug}/{rideIdentifier}/ajaxphotoview', name: 'caldera_criticalmass_photo_ajaxview', priority: 170)]
    public function ajaxphotoviewAction(
        Request $request,
        PhotoRepository $photoRepository
    ): Response {
        $photoId = $request->query->get('photoId');

        /** @var Photo|null $photo */
        $photo = $photoRepository->find($photoId);

        return new Response(null);
    }

    protected function setSeoMetaDetails(SeoPageInterface $seoPage, Photo $photo): void
    {
        $seoPage->setPreviewPhoto($photo);

        $ride = $photo->getRide();

        if (null === $ride) {
            return;
        }

        if ($photo->getLocation()) {
            $title = sprintf(
                'Fotos von der Critical Mass in %s am %s, %s',
                $ride->getCity()->getCity(),
                $ride->getDateTime()->format('d.m.Y'),
                $photo->getLocation()
            );
            $description = sprintf(
                'Schau dir Fotos von der %s an, aufgenommen am %s',
                $ride->getTitle(),
                $photo->getLocation()
            );
        } else {
            $title = sprintf(
                'Fotos von der Critical Mass in %s am %s',
                $ride->getCity()->getCity(),
                $ride->getDateTime()->format('d.m.Y')
            );
            $description = sprintf(
                'Schau dir Fotos von der %s an',
                $ride->getTitle()
            );
        }

        $seoPage
            ->setTitle($title)
            ->setDescription($description);
    }
}
