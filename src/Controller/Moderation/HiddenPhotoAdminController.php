<?php declare(strict_types=1);

namespace App\Controller\Moderation;

use App\Controller\AbstractController;
use App\Criticalmass\Image\HiddenPhoto\HiddenPhotoFileLocator;
use App\Criticalmass\Image\HiddenPhoto\PhotoFilePurger;
use App\Criticalmass\Image\HiddenPhoto\PhotoStillVisibleException;
use App\Criticalmass\Util\PageNumber;
use App\Entity\Photo;
use App\Entity\User;
use App\Form\Type\HiddenPhotoFilterType;
use App\Form\Type\PhotoPurgeType;
use App\Repository\PhotoRepository;
use Knp\Component\Pager\PaginatorInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Übersicht der deaktivierten und gelöschten Fotos; von hier lassen sich ihre
 * Bilddateien endgültig löschen.
 */
#[IsGranted('ROLE_ADMIN')]
class HiddenPhotoAdminController extends AbstractController
{
    private const int PER_PAGE = 30;

    #[Route('/moderation/fotos', name: 'caldera_criticalmass_moderation_hidden_photos', methods: ['GET'], priority: 120)]
    public function listAction(
        Request $request,
        PhotoRepository $photoRepository,
        PaginatorInterface $paginator,
        FormFactoryInterface $formFactory,
        HiddenPhotoFileLocator $locator,
    ): Response {
        $filter = $formFactory->createNamed('', HiddenPhotoFilterType::class);
        $filter->handleRequest($request);
        $status = $filter->isSubmitted() && $filter->isValid() ? ($filter->getData()['status'] ?? null) : null;

        $pagination = $paginator->paginate(
            $photoRepository->buildQueryHiddenPhotos($status),
            PageNumber::fromRequest($request),
            self::PER_PAGE,
        );

        $purgeForms = [];
        $hasFiles = [];

        /** @var Photo $photo */
        foreach ($pagination as $photo) {
            $purgeForms[$photo->getId()] = $this->purgeForm($formFactory, $photo, array_filter([
                'status' => $status,
                'page' => $pagination->getCurrentPageNumber() > 1 ? $pagination->getCurrentPageNumber() : null,
            ]))->createView();
            $hasFiles[$photo->getId()] = [] !== $locator->allFiles($photo);
        }

        return $this->render('Moderation/hidden_photos.html.twig', [
            'filter' => $filter->createView(),
            'pagination' => $pagination,
            'purgeForms' => $purgeForms,
            'hasFiles' => $hasFiles,
        ]);
    }

    #[Route('/moderation/fotos/{id}/endgueltig-loeschen', requirements: ['id' => '\d+'], name: 'caldera_criticalmass_moderation_photo_purge', methods: ['POST'], priority: 120)]
    public function purgeAction(
        Request $request,
        #[MapEntity(id: 'id')] Photo $photo,
        #[CurrentUser] User $administrator,
        FormFactoryInterface $formFactory,
        PhotoFilePurger $purger,
    ): Response {
        $form = $this->purgeForm($formFactory, $photo);
        $form->handleRequest($request);
        $back = $this->redirectToRoute('caldera_criticalmass_moderation_hidden_photos', array_filter([
            'status' => $request->query->get('status'),
            'page' => $request->query->getInt('page') ?: null,
        ]));

        if (!$form->isSubmitted() || !$form->isValid()) {
            $this->addFlash('danger', 'Das Formular war abgelaufen. Bitte noch einmal versuchen.');

            return $back;
        }

        try {
            $removed = $purger->purge($photo, $administrator);
        } catch (PhotoStillVisibleException) {
            // Seit dem Laden der Seite wieder eingeblendet.
            $this->addFlash('danger', sprintf('Foto %d ist sichtbar und wird nicht gelöscht.', $photo->getId()));

            return $back;
        }

        $this->addFlash('success', sprintf('Foto %d: %d %s endgültig gelöscht.', $photo->getId(), $removed, 1 === $removed ? 'Datei' : 'Dateien'));

        return $back;
    }

    /**
     * @param array<string, int|string> $query Filter und Seite, damit es danach dort weitergeht
     */
    private function purgeForm(FormFactoryInterface $formFactory, Photo $photo, array $query = []): FormInterface
    {
        return $formFactory->createNamed(sprintf('photo_purge_%d', $photo->getId()), PhotoPurgeType::class, null, [
            'action' => $this->generateUrl('caldera_criticalmass_moderation_photo_purge', ['id' => $photo->getId(), ...$query]),
        ]);
    }
}
