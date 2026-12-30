<?php declare(strict_types=1);

namespace App\Controller\Photo;

use App\Controller\AbstractController;
use App\Criticalmass\Image\HiddenPhoto\HiddenPhotoFileLocator;
use App\Criticalmass\Image\HiddenPhoto\PhotoViewAccess;
use App\Criticalmass\Image\HiddenPhoto\PrivatePhotoRenderer;
use App\Entity\Photo;
use App\Twig\Extension\PhotoImageTwigExtension;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class HiddenPhotoController extends AbstractController
{
    /** Kurz genug, dass ein danach ausgeblendetes Foto bald aus dem Browser faellt. */
    private const int PRIVATE_IMAGE_MAX_AGE = 600;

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
     * Galerie-Fassung, die nicht öffentlich liegt (Foto deaktiviert, gelöscht, Tour
     * mit eingeschränktem Fotozugriff oder vor Gästen verschwommen), für alle, die sie
     * sehen dürfen. Über
     * Liip ginge das nicht: Jede Fassung dort landet in `public/media/cache`,
     * und nginx liefert sie jedem aus.
     */
    #[Route('/photo/{id}/image/{filter}', requirements: ['id' => '\d+', 'filter' => 'gallery_photo_(thumb|standard|large)'], name: 'caldera_criticalmass_photo_private_image', methods: ['GET'], priority: 180)]
    public function privateImageAction(Request $request, Photo $photo, string $filter, PhotoViewAccess $viewAccess, PrivatePhotoRenderer $renderer, PhotoImageTwigExtension $photoImage): Response
    {
        // Was oeffentlich liegt, rendert die Route nicht privat: Sonst legte jeder
        // anonyme Aufruf eine zweite Kopie unter var/photos-hidden an. Verschwimmt
        // das Foto vor Gaesten, werden sie auf die verschwommene Fassung geleitet.
        if ($photo->isRenditionPublic($filter) || ($photo->isPubliclyVisible() && null === $this->getUser())) {
            return new RedirectResponse($photoImage->photoImageUrl($photo, $filter));
        }

        // 404 statt 403: Eine Absage verriete, dass es das Foto gibt.
        if (!$viewAccess->mayView($photo)) {
            throw $this->createNotFoundException();
        }

        // Die Datei-Sitzung sperrt fuer die Dauer des Requests. Ohne diese Zeile
        // luden die Vorschaubilder einer Galerie nacheinander statt parallel.
        if ($request->hasSession() && $request->getSession()->isStarted()) {
            $request->getSession()->save();
        }

        $filename = $renderer->render($photo, $filter);

        if (null === $filename) {
            throw $this->createNotFoundException();
        }

        return $this->privateResponse($filename, $photo, $request, self::PRIVATE_IMAGE_MAX_AGE);
    }

    private function privateResponse(string $filename, Photo $photo, ?Request $request = null, int $maxAge = 0): BinaryFileResponse
    {
        $response = new BinaryFileResponse($filename, autoEtag: true, autoLastModified: true);
        $response->setPrivate();

        if ($maxAge > 0) {
            // Nur im Browser der berechtigten Person, nie in geteilten Caches.
            // Ohne den Kopf setzte der Session-Listener max-age=0 zurueck.
            $response->setMaxAge($maxAge);
            $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
        } else {
            $response->headers->addCacheControlDirective('no-store');
        }

        if (null !== $request) {
            $response->isNotModified($request);
        }

        $response->headers->set('X-Robots-Tag', 'noindex');
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, sprintf('photo-%d.jpg', $photo->getId()));

        return $response;
    }
}
