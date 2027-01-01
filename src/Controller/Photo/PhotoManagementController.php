<?php declare(strict_types=1);

namespace App\Controller\Photo;

use App\Controller\AbstractController;
use App\Criticalmass\City\CityVisibility;
use App\Criticalmass\Image\HiddenPhoto\PhotoVisibilityChanger;
use App\Criticalmass\Image\PhotoManipulator\CensorAreaOutsideImageException;
use App\Criticalmass\Image\PhotoManipulator\PhotoManipulatorInterface;
use App\Criticalmass\Image\PhotoManipulator\Storage\PhotoStorageInterface;
use App\Criticalmass\Image\PhotoPlacement\PlacementMap;
use App\Criticalmass\Image\PhotoUpdate\LockedPhotoUpdater;
use App\Criticalmass\Router\ObjectRouterInterface;
use App\Criticalmass\Util\PageNumber;
use App\Criticalmass\Visibility\ContentVisibility;
use App\Criticalmass\Visibility\HandlesClosedPlace;
use App\Entity\Photo;
use App\Entity\Ride;
use App\Entity\User;
use App\Form\Type\PhotoCensorType;
use App\Form\Type\PhotoCoordType;
use App\Form\Type\PhotoPositionsType;
use App\Repository\PhotoRepository;
use Knp\Component\Pager\PaginatorInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class PhotoManagementController extends AbstractController
{
    #[IsGranted('ROLE_USER')]
    #[Route('/photos/list', name: 'caldera_criticalmass_photo_user_list', priority: 180)]
    public function listAction(
        PhotoRepository $photoRepository,
        ?UserInterface $user = null
    ): Response {
        return $this->render('PhotoManagement/user_list.html.twig', [
            'result' => $photoRepository->findRidesWithPhotoCounterByUser($user),
        ]);
    }

    #[IsGranted('edit', 'photo')]
    #[Route('/managephotos/{id}/delete', requirements: ['id' => '\d+'], name: 'caldera_criticalmass_photo_delete', methods: ['POST'], priority: 170)]
    public function deleteAction(Request $request, Photo $photo, LockedPhotoUpdater $photoUpdater, PhotoVisibilityChanger $visibilityChanger): Response
    {
        $this->denyUnlessCsrfTokenValid($request, 'photo_delete_', $photo);
        $this->saveReferer($request);

        // Die Liip-Fassungen raeumt PhotoVisibilityListener nach dem Flush weg.
        $photoUpdater->update($photo, fn (Photo $photo) => $visibilityChanger->setDeleted($photo, true, $this->currentUser(), $this->isGranted('ROLE_ADMIN')));

        return $this->createRedirectResponseForSavedReferer($request);
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/{citySlug}/{rideIdentifier}/managephotos', name: 'caldera_criticalmass_photo_manage', priority: 170)]
    #[HandlesClosedPlace]
    public function manageAction(
        Request $request,
        PaginatorInterface $paginator,
        Ride $ride,
        PhotoRepository $photoRepository,
        PhotoStorageInterface $photoStorage,
        ContentVisibility $contentVisibility,
    ): Response {
        $query = $photoRepository->buildQueryPhotosByUserAndRide($this->getUser(), $ride);

        $pagination = $paginator->paginate(
            $query,
            PageNumber::fromRequest($request),
            32
        );

        // Die eigenen Fotos bleiben auch in einer abgeschalteten Stadt erreichbar.
        if (0 === $pagination->getTotalItemCount()) {
            $contentVisibility->denyUnlessAccessible($ride);
        }

        // Zensieren braucht die Originaldatei; fuer einen Teil des Bestands
        // gibt es nur noch Bildfassungen.
        $editableImages = [];

        foreach ($pagination as $photo) {
            $editableImages[$photo->getId()] = $photoStorage->exists($photo);
        }

        return $this->render('PhotoManagement/manage.html.twig', [
            'ride' => $ride,
            'pagination' => $pagination,
            'editableImages' => $editableImages,
        ]);
    }

    #[IsGranted('edit', 'photo')]
    #[Route('/photo/{id}/toggle', requirements: ['id' => '\d+'], name: 'caldera_criticalmass_photo_toggle', methods: ['POST'], priority: 170)]
    public function toggleAction(Request $request, Photo $photo, LockedPhotoUpdater $photoUpdater, PhotoVisibilityChanger $visibilityChanger): Response
    {
        $this->denyUnlessCsrfTokenValid($request, 'photo_toggle_', $photo);
        $this->saveReferer($request);

        // Ein von der Moderation ausgeblendetes Foto schaltet nur die
        // Moderation wieder ein (F25); der Changer wirft sonst eine 403.
        $enabled = !$photo->isEnabled();
        $photoUpdater->update($photo, fn (Photo $photo) => $visibilityChanger->setEnabled($photo, $enabled, $this->currentUser(), $this->isGranted('ROLE_ADMIN')));

        return $this->createRedirectResponseForSavedReferer($request);
    }

    #[IsGranted('edit', 'photo')]
    #[Route('/photo/{id}/featured', requirements: ['id' => '\d+'], name: 'caldera_criticalmass_photo_featured', methods: ['POST'], priority: 170)]
    public function featuredPhotoAction(Request $request, Photo $photo, ManagerRegistry $registry): Response
    {
        $this->denyUnlessCsrfTokenValid($request, 'photo_featured_', $photo);
        $this->saveReferer($request);

        $ride = $photo->getRide();

        // Der Menuepunkt heisst beim aktuellen Hauptbild "Hauptbild lösen" —
        // bisher setzte er es nur erneut.
        $ride->setFeaturedPhoto($ride->getFeaturedPhoto() === $photo ? null : $photo);

        $registry->getManager()->flush();

        return $this->createRedirectResponseForSavedReferer($request);
    }

    #[IsGranted('edit', 'photo')]
    #[Route('/photo/{id}/place', requirements: ['id' => '\d+'], name: 'caldera_criticalmass_photo_place_single', methods: ['GET', 'POST'], priority: 170)]
    public function placeSingleAction(
        Request $request,
        Photo $photo,
        ObjectRouterInterface $objectRouter,
        ManagerRegistry $registry,
        PlacementMap $placementMap,
        CityVisibility $cityVisibility,
    ): Response {
        // Geloeschte Fotos sehen nur Administratoren; 404 wie auf der Fotoseite.
        if ($photo->isDeleted() && !$this->isGranted('ROLE_ADMIN')) {
            throw $this->createNotFoundException();
        }

        // Die Seite zeigt Tracks und Routenverlauf der Tour.
        $cityVisibility->denyUnlessVisible($photo->getCity() ?? $photo->getRide()?->getCity());

        $tokenId = 'photo_place_' . $photo->getId();

        $form = $this->createForm(PhotoCoordType::class, PhotoCoordType::fieldsFor($photo), [
            'action' => $this->generateUrl('caldera_criticalmass_photo_place_single', ['id' => $photo->getId()]),
            'csrf_token_id' => $tokenId,
        ]);

        if ($request->isMethod(Request::METHOD_POST)) {
            // Ohne gueltiges Token eine 403, kein Formularfehler: Nichts aus
            // der Anfrage wird dann ausgewertet.
            $this->denyUnlessFormTokenValid($request, $form, $tokenId);

            $form->handleRequest($request);

            if (!$form->isSubmitted()) {
                throw new BadRequestHttpException();
            }

            $position = $form->isValid() ? PhotoCoordType::parse($form->getData()) : null;

            if (null !== $position) {
                // Beide null entfernt die Position; das Foto fuehrt seine
                // Geometrie selbst nach.
                $photo
                    ->setLatitude($position['latitude'])
                    ->setLongitude($position['longitude']);

                $registry->getManager()->flush();

                $this->addFlash('success', null === $position['latitude'] ? 'Position entfernt.' : 'Position gespeichert.');

                return new RedirectResponse($this->photoToolReturnUrl($photo, $objectRouter), Response::HTTP_SEE_OTHER);
            }
        }

        return $this->render('PhotoManagement/place.html.twig', [
            'photo' => $photo,
            'form' => $form,
            'map' => $placementMap->forPhoto($photo),
            'returnUrl' => $this->photoToolReturnUrl($photo, $objectRouter),
        ]);
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/{citySlug}/{rideIdentifier}/relocatephotos', name: 'caldera_criticalmass_photo_relocate', methods: ['GET', 'POST'], priority: 170)]
    public function relocateAction(
        Request $request,
        Ride $ride,
        PhotoRepository $photoRepository,
        ObjectRouterInterface $objectRouter,
        ManagerRegistry $registry,
        PlacementMap $placementMap,
        CityVisibility $cityVisibility,
    ): Response {
        $user = $this->currentUser();

        if (null === $user) {
            throw $this->createAccessDeniedException();
        }

        // Die Seite zeigt Tracks und Routenverlauf der Tour.
        $cityVisibility->denyUnlessVisible($ride->getCity());

        // Wie "Fotos bearbeiten": die eigenen, nicht geloeschten Fotos dieser
        // Tour — auch fuer Administratoren. Nur sie lassen sich hier aendern.
        $photos = [];

        foreach ($photoRepository->findPhotosByUserAndRide($user, $ride) as $photo) {
            $photos[$photo->getId()] = $photo;
        }

        $url = $objectRouter->generate($ride, 'caldera_criticalmass_photo_relocate');
        $tokenId = 'photo_relocate_' . $ride->getId();

        $form = $this->createForm(PhotoPositionsType::class, null, [
            'action' => $url,
            'csrf_token_id' => $tokenId,
        ]);

        if ($request->isMethod(Request::METHOD_POST)) {
            // Ohne gueltiges Token eine 403, kein Formularfehler: Nichts aus
            // der Anfrage wird dann ausgewertet.
            $this->denyUnlessFormTokenValid($request, $form, $tokenId);

            $form->handleRequest($request);

            if (!$form->isSubmitted()) {
                throw new BadRequestHttpException();
            }

            $positions = $form->isValid() ? PhotoPositionsType::parse($form->getData()) : null;

            if (null !== $positions) {
                // Ganz oder gar nicht: Nennt die Liste ein Foto, das nicht zu
                // den eigenen dieser Tour gehoert, wird nichts gespeichert —
                // und nicht verraten, welches es war.
                foreach ($positions as $position) {
                    if (!isset($photos[$position['id']])) {
                        $positions = null;
                        $form->addError(new FormError(PhotoPositionsType::MESSAGE_INVALID));

                        break;
                    }
                }
            }

            if (null !== $positions) {
                // Beide null entfernt die Position; das Foto fuehrt seine
                // Geometrie selbst nach.
                foreach ($positions as $position) {
                    $photos[$position['id']]
                        ->setLatitude($position['latitude'])
                        ->setLongitude($position['longitude']);
                }

                $registry->getManager()->flush();

                $this->addFlash('success', 'Positionen gespeichert.');

                return new RedirectResponse($url, Response::HTTP_SEE_OTHER);
            }
        }

        $fields = [];

        foreach ($photos as $id => $photo) {
            $fields[$id] = PhotoCoordType::fieldsFor($photo);
        }

        return $this->render('PhotoManagement/relocate.html.twig', [
            'ride' => $ride,
            'photos' => array_values($photos),
            'fields' => $fields,
            'form' => $form,
            'map' => $placementMap->forRide($ride),
            'returnUrl' => $objectRouter->generate($ride, 'caldera_criticalmass_photo_manage'),
        ]);
    }

    #[IsGranted('edit', 'photo')]
    #[Route('/photo/{id}/rotate', requirements: ['id' => '\d+'], name: 'caldera_criticalmass_photo_rotate', methods: ['POST'], priority: 170)]
    public function rotateAction(
        Request $request,
        Photo $photo,
        PhotoManipulatorInterface $photoManipulator,
        PhotoStorageInterface $photoStorage,
        #[Target] RateLimiterFactoryInterface $photoRotateLimiter,
    ): Response {
        $this->denyUnlessCsrfTokenValid($request, 'photo_rotate_', $photo);
        $this->denyUnlessImageEditable($photo, $photoStorage);
        // Gleicher teurer Pfad wie Zensieren (ganzes Bild dekodieren, alle Fassungen
        // neu bauen), das Token ist wiederverwendbar (F31).
        $this->throttle($photoRotateLimiter);
        $this->saveReferer($request);

        // The template forms post direction=left|right; rotate right (clockwise)
        // is the default, rotate left (counter-clockwise) uses a negative angle.
        $angle = $request->request->get('direction') === 'left' ? -90 : 90;

        $photoManipulator
            ->open($photo)
            ->rotate($angle)
            ->save();

        return $this->createRedirectResponseForSavedReferer($request);
    }

    #[IsGranted('edit', 'photo')]
    #[Route('/photo/{id}/censor', requirements: ['id' => '\d+'], name: 'caldera_criticalmass_photo_censor', methods: ['GET', 'POST'], priority: 170)]
    public function censorAction(
        Request $request,
        Photo $photo,
        PhotoManipulatorInterface $photoManipulator,
        PhotoStorageInterface $photoStorage,
        ObjectRouterInterface $objectRouter,
        #[Target] RateLimiterFactoryInterface $photoCensorLimiter,
    ): Response {
        $this->denyUnlessImageEditable($photo, $photoStorage);

        $tokenId = 'photo_censor_' . $photo->getId();

        $form = $this->createForm(PhotoCensorType::class, null, [
            'action' => $this->generateUrl('caldera_criticalmass_photo_censor', ['id' => $photo->getId()]),
            'csrf_token_id' => $tokenId,
        ]);

        if ($request->isMethod(Request::METHOD_POST)) {
            // Ohne gueltiges Token eine 403, kein Formularfehler (F31): Nichts
            // aus der Anfrage wird dann ausgewertet.
            $this->denyUnlessFormTokenValid($request, $form, $tokenId);

            $form->handleRequest($request);

            if (!$form->isSubmitted()) {
                throw new BadRequestHttpException();
            }

            $censor = $form->isValid() ? PhotoCensorType::parse($form->getData()) : null;

            if (null !== $censor) {
                // Zensieren dekodiert das Bild in voller Aufloesung und baut
                // alle Fassungen neu; das Token ist wiederverwendbar (F31).
                $this->throttle($photoCensorLimiter);

                try {
                    $photoManipulator->open($photo);

                    // Die Flaechen gelten fuer das Bild, das die Seite gezeigt hat. Wurde es
                    // inzwischen gedreht oder zensiert, laegen sie an der falschen Stelle.
                    if (PhotoCensorType::imageKey($photo) === ($form->getData()['image'] ?? null)) {
                        $photoManipulator
                            ->censor($censor['areas'], $censor['width'], $censor['height'])
                            ->save();

                        $this->addFlash('success', 'Foto gespeichert.');

                        return new RedirectResponse($this->photoToolReturnUrl($photo, $objectRouter), Response::HTTP_SEE_OTHER);
                    }

                    $form->addError(new FormError(PhotoCensorType::MESSAGE_CHANGED));
                } catch (CensorAreaOutsideImageException) {
                    $form->addError(new FormError(PhotoCensorType::MESSAGE_INVALID));
                } finally {
                    $photoManipulator->close();
                }
            }
        }

        return $this->render('PhotoManagement/censor.html.twig', [
            'photo' => $photo,
            'form' => $form,
            'imageKey' => PhotoCensorType::imageKey($photo),
            'returnUrl' => $this->photoToolReturnUrl($photo, $objectRouter),
        ]);
    }

    /**
     * Wohin es nach einem Foto-Werkzeug zurueckgeht: Wer eigene Fotos einer
     * Tour bearbeitet, kommt aus deren Fotoverwaltung und arbeitet dort weiter.
     * Sonst (fremdes Foto, Foto ohne Tour) auf die Fotoseite.
     */
    private function photoToolReturnUrl(Photo $photo, ObjectRouterInterface $objectRouter): string
    {
        $ride = $photo->getRide();

        if (null !== $ride && $photo->getUser() === $this->getUser()) {
            return $objectRouter->generate($ride, 'caldera_criticalmass_photo_manage');
        }

        return $this->generateUrl('caldera_criticalmass_photo_show', ['id' => $photo->getId()]);
    }

    /**
     * Drehen und Zensieren: Geloeschte Fotos sehen nur Administratoren; 404 wie auf der
     * Fotoseite. Ohne Originaldatei (nur noch Bildfassungen vorhanden) gibt es nichts zu bearbeiten.
     */
    private function denyUnlessImageEditable(Photo $photo, PhotoStorageInterface $photoStorage): void
    {
        if (($photo->isDeleted() && !$this->isGranted('ROLE_ADMIN')) || !$photoStorage->exists($photo)) {
            throw $this->createNotFoundException();
        }
    }

    /**
     * Prueft das CSRF-Token eines Formulars, bevor das Formular die Anfrage
     * auswertet. Die Formularpruefung selbst machte daraus nur einen
     * Eingabefehler (422); verlangt ist eine 403.
     */
    private function denyUnlessFormTokenValid(Request $request, FormInterface $form, string $tokenId): void
    {
        $data = $request->request->all()[$form->getName()] ?? null;
        $token = \is_array($data) && \is_string($data['_token'] ?? null) ? $data['_token'] : '';

        if (!$this->isCsrfTokenValid($tokenId, $token)) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
    }

    /**
     * Foto-Aktionen laufen nur per POST mit CSRF-Token (`<intent><Foto-ID>`),
     * damit ein eingebettetes Bild oder ein fremder Link sie nicht ausloest.
     */
    private function denyUnlessCsrfTokenValid(Request $request, string $intent, Photo $photo): void
    {
        if (!$this->isCsrfTokenValid($intent . $photo->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
    }

    private function currentUser(): ?User
    {
        $user = $this->getUser();

        return $user instanceof User ? $user : null;
    }

    protected function saveReferer(Request $request): ?string
    {
        $referer = $request->headers->get('referer');

        if ($referer && !$this->isLocalUrl($referer, $request)) {
            $referer = '/';
        }

        $request->getSession()->set('referer', $referer);

        return $referer;
    }

    protected function getSavedReferer(Request $request): ?string
    {
        return $request->getSession()->get('referer');
    }

    protected function createRedirectResponseForSavedReferer(Request $request): RedirectResponse
    {
        $referer = $this->getSavedReferer($request);

        if (!$referer || !$this->isLocalUrl($referer, $request)) {
            return new RedirectResponse('/');
        }

        return new RedirectResponse($referer);
    }

    private function isLocalUrl(string $url, Request $request): bool
    {
        $parsedUrl = parse_url($url);

        if (!isset($parsedUrl['host'])) {
            return true;
        }

        return $parsedUrl['host'] === $request->getHost();
    }
}
