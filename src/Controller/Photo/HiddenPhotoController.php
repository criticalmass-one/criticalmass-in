<?php declare(strict_types=1);

namespace App\Controller\Photo;

use App\Controller\AbstractController;
use App\Criticalmass\Image\HiddenPhoto\HiddenPhotoFileLocator;
use App\Entity\Photo;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class HiddenPhotoController extends AbstractController
{
    /**
     * Liefert das Bild eines gelöschten oder deaktivierten Fotos an Administratoren aus.
     * Die Datei liegt außerhalb von `public/`, deshalb geht es nicht über LiipImagine.
     */
    #[Route('/photo/{id}/hidden-image', requirements: ['id' => '\d+'], name: 'caldera_criticalmass_photo_hidden_image', methods: ['GET'], priority: 180)]
    #[IsGranted('ROLE_ADMIN')]
    public function imageAction(Request $request, Photo $photo, HiddenPhotoFileLocator $locator): BinaryFileResponse
    {
        // ?groesse=klein liefert das Vorschaubild für die Admin-Liste.
        $filename = $locator->locate($photo, 'klein' === $request->query->get('groesse'));

        if (null === $filename) {
            throw $this->createNotFoundException();
        }

        $response = new BinaryFileResponse($filename);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, sprintf('photo-%d.jpg', $photo->getId()));

        return $response;
    }
}
