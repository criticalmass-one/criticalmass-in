<?php declare(strict_types=1);

namespace App\Controller\Upload;

use App\Criticalmass\Visibility\ContentPlace;
use App\Controller\AbstractController;
use App\Criticalmass\MassTrackImport\FileTrackImporter\FileTrackImporterInterface;
use App\Criticalmass\MassTrackImport\FileTrackImporter\TrackCandidateConsumedException;
use App\Criticalmass\MassTrackImport\Review\TrackCandidateRemover;
use App\Criticalmass\MassTrackImport\Review\TrackReviewAssembler;
use App\Criticalmass\MassTrackImport\Review\TrackReviewItem;
use App\Criticalmass\PhotoImport\PhotoCandidateImporter\PhotoCandidateImporterInterface;
use App\Criticalmass\PhotoImport\Review\CandidatePreviewThumbnailer;
use App\Criticalmass\PhotoImport\Review\UploadReviewAssembler;
use App\Criticalmass\Util\PageNumber;
use App\Entity\PhotoImportCandidate;
use App\Entity\Ride;
use App\Entity\TrackImportCandidate;
use App\Entity\User;
use App\Form\Type\TrackCandidateReviewType;
use App\Form\Type\TrackReviewBulkType;
use App\Repository\PhotoImportCandidateRepository;
use App\Repository\TrackImportCandidateRepository;
use Knp\Component\Pager\PaginatorInterface;
use League\Flysystem\FilesystemOperator;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\Form\ClickableInterface;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Unified review of everything a user has uploaded: parked/matched tracks and photo
 * galleries. Photos are confirmed, reassigned or rejected per whole gallery (never per
 * single photo); reassignment — for tracks and galleries alike — is restricted to rides
 * on the same date. Tracks are reviewed per file through TrackCandidateReviewType: any ride
 * in the file's time window can be chosen; the old BulkTrackReviewController routes remain.
 */
class UnifiedReviewController extends AbstractController
{
    private const int TRACKS_PER_PAGE = 50;

    #[IsGranted('ROLE_USER')]
    #[Route('/upload/review', name: 'caldera_criticalmass_unified_review', methods: ['GET'], priority: 310)]
    public function listAction(
        Request $request,
        PaginatorInterface $paginator,
        UploadReviewAssembler $assembler,
        TrackReviewAssembler $trackReviewAssembler,
        FormFactoryInterface $formFactory,
        #[CurrentUser] User $user,
    ): Response {
        /** @var TrackImportCandidateRepository $repository */
        $repository = $this->managerRegistry->getRepository(TrackImportCandidate::class);
        $counts = $repository->countReviewableUploads($user);

        // Nach dem Übernehmen oder Verwerfen kann die letzte Seite leer sein.
        $lastPage = max(1, (int) ceil(array_sum($counts) / self::TRACKS_PER_PAGE));
        $pagination = $paginator->paginate($repository->findReviewableUploadsQuery($user), min($lastPage, PageNumber::fromRequest($request)), self::TRACKS_PER_PAGE, [
            // Die Reihenfolge steht fest, kein Sortieren über die Adresse.
            PaginatorInterface::SORT_FIELD_ALLOW_LIST => [],
        ]);

        $items = [];
        foreach ($pagination as $candidate) {
            $items[] = $trackReviewAssembler->item($candidate, $user);
        }

        $trackForms = [];
        foreach ($items as $item) {
            $trackForms[$item->candidate->getId()] = $this->trackForm($formFactory, $item, $pagination->getCurrentPageNumber())->createView();
        }

        $matched = array_values(array_filter($items, static fn (TrackReviewItem $item): bool => $item->isMatched()));
        $unresolved = array_values(array_filter($items, static fn (TrackReviewItem $item): bool => !$item->isMatched()));

        return $this->render('Upload/unified-review.html.twig', [
            'matchedTracks' => $trackReviewAssembler->byMonth($matched),
            'unresolvedTracks' => $trackReviewAssembler->byMonth($unresolved),
            'matchedTrackCount' => $counts['matched'],
            'unresolvedTrackCount' => $counts['unresolved'],
            'pagination' => $pagination,
            'trackForms' => $trackForms,
            'bulkForm' => [] !== $items ? $this->bulkForm($formFactory)->createView() : null,
            'photoGalleries' => $assembler->photoGalleries($user),
        ]);
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/upload/review/track/{id}', name: 'caldera_criticalmass_unified_review_track', requirements: ['id' => '\d+'], methods: ['POST'], priority: 310)]
    public function trackAction(
        Request $request,
        #[MapEntity(id: 'id')] ?TrackImportCandidate $candidate,
        TrackReviewAssembler $trackReviewAssembler,
        TrackCandidateRemover $remover,
        FileTrackImporterInterface $fileTrackImporter,
        FormFactoryInterface $formFactory,
        LoggerInterface $logger,
        #[CurrentUser] User $user,
    ): Response {
        // Doppelklick: Die erste Anfrage hat den Kandidaten schon verarbeitet.
        if (null === $candidate) {
            return $this->redirectConsumed($request);
        }

        $this->assertTrackOwnership($candidate, $user);

        $form = $this->trackForm($formFactory, $trackReviewAssembler->item($candidate, $user));
        $form->handleRequest($request);

        if (!$form->isSubmitted() || !$form->isValid()) {
            $this->addFlash('danger', 'Bitte wähle eine Tour aus der Liste.');

            return $this->redirectToPage($request);
        }

        if ($this->clicked($form, 'reject')) {
            $remover->remove($candidate);
            $this->addFlash('info', sprintf('„%s“ wurde verworfen.', $candidate->getOriginalName()));

            return $this->redirectToPage($request);
        }

        $ride = $form->get('ride')->getData();

        if (!$ride instanceof Ride) {
            return $this->redirectToPage($request);
        }

        $candidate->setRide($ride);

        // Nach dem Entfernen trägt das Objekt keine ID mehr, auch wenn das zurückgerollt wird.
        $candidateId = $candidate->getId();

        try {
            $track = $fileTrackImporter->importCandidate($candidate);
            $this->addFlash('success', sprintf('Track für „%s“ übernommen.', $ride->getTitle()));
            $this->addTrackPrivacyFlash($track);
        } catch (TrackCandidateConsumedException) {
            return $this->redirectConsumed($request);
        } catch (\RuntimeException $exception) {
            $logger->error('Track review confirm failed', ['candidate' => $candidateId, 'exception' => $exception]);
            $this->addFlash('danger', sprintf('Track für „%s“ konnte nicht übernommen werden.', $ride->getTitle()));
        }

        return $this->redirectToPage($request);
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/upload/review/tracks', name: 'caldera_criticalmass_unified_review_tracks', methods: ['POST'], priority: 310)]
    public function tracksBulkAction(
        Request $request,
        TrackCandidateRemover $remover,
        FileTrackImporterInterface $fileTrackImporter,
        FormFactoryInterface $formFactory,
        LoggerInterface $logger,
        #[CurrentUser] User $user,
    ): Response {
        $form = $this->bulkForm($formFactory);
        $form->handleRequest($request);

        if (!$form->isSubmitted() || !$form->isValid()) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }

        /** @var TrackImportCandidateRepository $repository */
        $repository = $this->managerRegistry->getRepository(TrackImportCandidate::class);

        if ($this->clicked($form, 'rejectUnresolved')) {
            $candidates = $repository->findParkedUploadCandidatesForUser($user);

            foreach ($candidates as $candidate) {
                $remover->remove($candidate, false);
            }

            $this->managerRegistry->getManager()->flush();
            $this->addFlash('info', sprintf('%d ungeklärte Datei(en) verworfen.', count($candidates)));

            return $this->redirectToRoute('caldera_criticalmass_unified_review');
        }

        $imported = 0;
        $failed = 0;
        $importedTracks = [];

        $candidateIds = array_map(static fn (TrackImportCandidate $candidate): int => $candidate->getId(), $repository->findMatchedUploadCandidatesForUser($user));

        foreach ($candidateIds as $candidateId) {
            // Neu holen: Ein gescheiterter Import setzt den EntityManager zurück, die
            // vorher geladenen Kandidaten gehören dann zu keinem mehr.
            $candidate = $repository->find($candidateId);

            if (null === $candidate) {
                continue;
            }

            try {
                $importedTracks[] = $fileTrackImporter->importCandidate($candidate);
                ++$imported;
            } catch (TrackCandidateConsumedException) {
                continue;
            } catch (\RuntimeException $exception) {
                // Eine kaputte Datei darf den Rest nicht aufhalten.
                $logger->error('Track review confirm-all failed for candidate', ['candidate' => $candidateId, 'exception' => $exception]);
                ++$failed;
            }
        }

        $this->addFlash('success', sprintf('%d Track(s) übernommen.', $imported));

        if (1 === count($importedTracks)) {
            $this->addTrackPrivacyFlash($importedTracks[0]);
        } elseif (count($importedTracks) > 1) {
            $this->addTrackPrivacyFlash();
        }

        if ($failed > 0) {
            $this->addFlash('warning', sprintf('%d Datei(en) konnten nicht übernommen werden und bleiben zur Prüfung.', $failed));
        }

        return $this->redirectToRoute('caldera_criticalmass_unified_review');
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/upload/review/photos/{galleryKey}/confirm', name: 'caldera_criticalmass_unified_review_photos_confirm', requirements: ['galleryKey' => '[\w-]+'], methods: ['POST'], priority: 310)]
    public function confirmGalleryAction(
        Request $request,
        string $galleryKey,
        UploadReviewAssembler $assembler,
        PhotoCandidateImporterInterface $importer,
        LoggerInterface $logger,
        #[CurrentUser] User $user,
    ): Response {
        $this->assertCsrf($request, 'unified_review');

        $candidates = $this->galleryCandidates($user, $galleryKey);

        if ($candidates === []) {
            return $this->redirectToRoute('caldera_criticalmass_unified_review');
        }

        $ride = $this->resolveRide($request);
        $galleryDate = $candidates[0]->getExifCreationDate();

        if ($ride === null || !$this->isRideOnDate($ride, $assembler->ridesOnDate($galleryDate))) {
            $this->addFlash('danger', 'Bitte wähle eine Tour vom selben Tag aus.');

            return $this->redirectToRoute('caldera_criticalmass_unified_review');
        }

        try {
            $photos = $importer->importGallery($candidates, $ride);
            $this->addFlash('success', sprintf('%d Foto(s) wurden der Tour „%s“ zugeordnet.', count($photos), $ride->getTitle()));
        } catch (\RuntimeException $exception) {
            $logger->error('Gallery confirm failed', ['galleryKey' => $galleryKey, 'exception' => $exception]);
            $this->addFlash('danger', 'Die Galerie konnte nicht importiert werden.');
        }

        return $this->redirectToRoute('caldera_criticalmass_unified_review');
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/upload/review/photos/{galleryKey}/reject', name: 'caldera_criticalmass_unified_review_photos_reject', requirements: ['galleryKey' => '[\w-]+'], methods: ['POST'], priority: 310)]
    public function rejectGalleryAction(
        Request $request,
        string $galleryKey,
        FilesystemOperator $photoCandidateFilesystem,
        #[CurrentUser] User $user,
    ): Response {
        $this->assertCsrf($request, 'unified_review');

        $candidates = $this->galleryCandidates($user, $galleryKey);
        $manager = $this->managerRegistry->getManager();

        /** @var PhotoImportCandidateRepository $repository */
        $repository = $this->managerRegistry->getRepository(PhotoImportCandidate::class);

        foreach ($candidates as $candidate) {
            $storagePath = $candidate->getStagedFilename();

            if ($storagePath !== null && !$repository->isStagedFileShared($candidate) && $photoCandidateFilesystem->fileExists($storagePath)) {
                $photoCandidateFilesystem->delete($storagePath);
            }

            $manager->remove($candidate);
        }

        $manager->flush();

        $this->addFlash('info', sprintf('%d Foto(s) wurden verworfen.', count($candidates)));

        return $this->redirectToRoute('caldera_criticalmass_unified_review');
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/upload/review/photo/{id}/preview', name: 'caldera_criticalmass_unified_review_photo_preview', requirements: ['id' => '\d+'], methods: ['GET'], priority: 310)]
    public function photoPreviewAction(
        #[MapEntity(id: 'id')] PhotoImportCandidate $candidate,
        FilesystemOperator $photoCandidateFilesystem,
        CandidatePreviewThumbnailer $thumbnailer,
        #[CurrentUser] User $user,
    ): Response {
        if ($candidate->getUser() !== $user) {
            throw new AccessDeniedHttpException();
        }

        $storagePath = $candidate->getStagedFilename();

        if ($storagePath === null || !$photoCandidateFilesystem->fileExists($storagePath)) {
            throw new NotFoundHttpException();
        }

        // Computed once per staged file (finding G10); the staged name is content-addressed.
        $thumbnail = $thumbnailer->cachedThumbnail($storagePath, static fn (): string => $photoCandidateFilesystem->read($storagePath));

        return new Response($thumbnail ?? $photoCandidateFilesystem->read($storagePath), Response::HTTP_OK, [
            'Content-Type' => $thumbnail !== null ? 'image/jpeg' : ($candidate->getMimeType() ?? 'application/octet-stream'),
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    /**
     * @return list<PhotoImportCandidate>
     */
    private function galleryCandidates(User $user, string $galleryKey): array
    {
        /** @var PhotoImportCandidateRepository $repository */
        $repository = $this->managerRegistry->getRepository(PhotoImportCandidate::class);

        return array_values(array_filter(
            $repository->findActiveForUser($user),
            static fn (PhotoImportCandidate $candidate): bool => ($candidate->getGalleryKey() ?? UploadReviewAssembler::UNDATED_KEY) === $galleryKey,
        ));
    }

    private function resolveRide(Request $request): ?Ride
    {
        $rideId = $request->request->get('rideId');

        if (!is_numeric($rideId)) {
            return null;
        }

        $ride = $this->managerRegistry->getRepository(Ride::class)->find((int) $rideId);

        return $ride instanceof Ride && ContentPlace::isOpen($ride) ? $ride : null;
    }

    /**
     * @param list<Ride> $rides
     */
    private function isRideOnDate(Ride $ride, array $rides): bool
    {
        foreach ($rides as $candidateRide) {
            if ($candidateRide->getId() === $ride->getId()) {
                return true;
            }
        }

        return false;
    }

    private function assertCsrf(Request $request, string $tokenId): void
    {
        if (!$this->isCsrfTokenValid($tokenId, (string) $request->request->get('_token'))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
    }

    private function trackForm(FormFactoryInterface $formFactory, TrackReviewItem $item, int $page = 1): FormInterface
    {
        $id = (int) $item->candidate->getId();

        return $formFactory->createNamed('track_' . $id, TrackCandidateReviewType::class, ['ride' => $item->preselectedRide()], [
            'rides' => $item->rideChoices,
            'action' => $this->generateUrl('caldera_criticalmass_unified_review_track', ['id' => $id] + ($page > 1 ? ['page' => $page] : [])),
        ]);
    }

    private function bulkForm(FormFactoryInterface $formFactory): FormInterface
    {
        return $formFactory->createNamed('track_review_bulk', TrackReviewBulkType::class, null, [
            'action' => $this->generateUrl('caldera_criticalmass_unified_review_tracks'),
        ]);
    }

    private function clicked(FormInterface $form, string $button): bool
    {
        if (!$form->has($button)) {
            return false;
        }

        $child = $form->get($button);

        return $child instanceof ClickableInterface && $child->isClicked();
    }

    private function redirectConsumed(Request $request): Response
    {
        $this->addFlash('info', 'Diese Datei wurde bereits übernommen oder verworfen.');

        return $this->redirectToPage($request);
    }

    private function redirectToPage(Request $request): Response
    {
        $page = PageNumber::fromRequest($request);

        return $this->redirectToRoute('caldera_criticalmass_unified_review', $page > 1 ? ['page' => $page] : []);
    }

    private function assertTrackOwnership(TrackImportCandidate $candidate, User $user): void
    {
        if ($candidate->getUser() !== $user) {
            throw new AccessDeniedHttpException();
        }
    }
}
