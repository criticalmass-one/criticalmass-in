<?php declare(strict_types=1);

namespace App\Controller\Photo;

use App\Controller\AbstractController;
use App\Criticalmass\Image\HiddenPhoto\HiddenPhotoFileLocator;
use App\Criticalmass\Image\HiddenPhoto\PhotoViewAccess;
use App\Criticalmass\Image\HiddenPhoto\PrivatePhotoRenderer;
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

        return $this->privateResponse($filename, $photo);
    }

    /**
     * Galerie-Fassung eines nicht öffentlichen Fotos (deaktiviert, gelöscht oder
     * Tour mit eingeschränktem Fotozugriff) für alle, die es sehen dürfen. Über
     * Liip ginge das nicht: Jede Fassung dort landet in `public/media/cache`,
     * und nginx liefert sie jedem aus.
     */
    #[Route('/photo/{id}/image/{filter}', requirements: ['id' => '\d+', 'filter' => 'gallery_photo_(thumb|standard|large)'], name: 'caldera_criticalmass_photo_private_image', methods: ['GET'], priority: 180)]
    public function privateImageAction(Photo $photo, string $filter, PhotoViewAccess $viewAccess, PrivatePhotoRenderer $renderer): BinaryFileResponse
    {
        // 404 statt 403: Eine Absage verriete, dass es das Foto gibt.
        if (!$viewAccess->mayView($photo)) {
            throw $this->createNotFoundException();
        }

        $filename = $renderer->render($photo, $filter);

        if (null === $filename) {
            throw $this->createNotFoundException();
        }

        return $this->privateResponse($filename, $photo);
    }

    private function privateResponse(string $filename, Photo $photo): BinaryFileResponse
    {
        $response = new BinaryFileResponse($filename);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, sprintf('photo-%d.jpg', $photo->getId()));

        return $response;
    }
}
