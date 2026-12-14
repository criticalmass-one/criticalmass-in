<?php declare(strict_types=1);

namespace App\Controller\Upload;

use App\Controller\AbstractController;
use App\Criticalmass\MassTrackImport\Review\TrackReviewAssembler;
use App\Criticalmass\PhotoImport\Review\AssignedGallery;
use App\Criticalmass\PhotoImport\Review\GalleryAutoAssigner;
use App\Criticalmass\PhotoImport\Review\UploadReviewAssembler;
use App\Criticalmass\Router\ObjectRouterInterface;
use App\Criticalmass\Upload\UploadDispatcherInterface;
use App\Entity\User;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Unified upload: users drop GPX/FIT/TCX tracks and image files together. Each file is
 * posted individually (one request per file) and routed by the UploadDispatcher to the
 * track or photo pipeline. Tracks that clearly belong to a ride are published at once;
 * photos are assigned per day when the batch is finished (assignPhotosAction). Only what
 * stays unclear waits on the page itself, which UnifiedReviewController renders.
 */
class UnifiedUploadController extends AbstractController
{
    #[IsGranted('ROLE_USER')]
    #[Route('/upload/file', name: 'caldera_criticalmass_unified_upload_file', methods: ['POST'], priority: 310)]
    public function uploadFileAction(
        Request $request,
        UploadDispatcherInterface $uploadDispatcher,
        #[Target] RateLimiterFactoryInterface $uploadLimiter,
        ObjectRouterInterface $objectRouter,
        #[CurrentUser] ?User $user = null,
    ): JsonResponse {
        if (!$this->isCsrfTokenValid('unified_upload', (string) $request->request->get('_token'))) {
            return $this->statusResponse('error', 'Ungültiges Sicherheits-Token — bitte lade die Seite neu.', Response::HTTP_FORBIDDEN);
        }

        if (!$user instanceof User) {
            return $this->statusResponse('error', 'Bitte melde dich an, um Dateien hochzuladen.', Response::HTTP_FORBIDDEN);
        }

        if (false === $uploadLimiter->create('user-' . $user->getId())->consume()->isAccepted()) {
            return $this->statusResponse('error', 'Zu viele Uploads in kurzer Zeit. Bitte warte einen Moment.', Response::HTTP_TOO_MANY_REQUESTS);
        }

        $uploadedFile = $request->files->get('file');

        if (!$uploadedFile instanceof UploadedFile) {
            return $this->statusResponse('error', 'Es wurde keine Datei übertragen.', Response::HTTP_BAD_REQUEST);
        }

        // Ein Upload jenseits von upload_max_filesize kommt ohne temporäre Datei an:
        // getPathname() ist dann leer, und der Normalizer würde daran mit einem 500er
        // scheitern. Symfony kennt den Grund und formuliert ihn aus.
        if (!$uploadedFile->isValid()) {
            return $this->statusResponse('error', $uploadedFile->getErrorMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $result = $uploadDispatcher->dispatch(
                $uploadedFile->getPathname(),
                $uploadedFile->getClientOriginalName(),
                $user,
            );
        } catch (\RuntimeException $exception) {
            return $this->statusResponse('error', $exception->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return new JsonResponse([
            'status' => $result->status,
            'kind' => $result->kind,
            'message' => $result->message,
            'ride' => $result->ride?->getTitle(),
            'url' => null !== $result->ride ? $objectRouter->generate($result->ride) : null,
        ]);
    }

    /**
     * Abschluss eines Stapels: Galerien, deren Tour feststeht, gehen an ihre Tour. Die Antwort
     * nennt sie und sagt, wie viel noch von Hand zuzuordnen ist.
     */
    #[IsGranted('ROLE_USER')]
    #[Route('/upload/photos/assign', name: 'caldera_criticalmass_unified_upload_assign_photos', methods: ['POST'], priority: 310)]
    public function assignPhotosAction(
        Request $request,
        GalleryAutoAssigner $galleryAutoAssigner,
        UploadReviewAssembler $assembler,
        TrackReviewAssembler $trackReviewAssembler,
        ObjectRouterInterface $objectRouter,
        #[CurrentUser] User $user,
    ): JsonResponse {
        if (!$this->isCsrfTokenValid('unified_upload', (string) $request->request->get('_token'))) {
            return $this->statusResponse('error', 'Ungültiges Sicherheits-Token — bitte lade die Seite neu.', Response::HTTP_FORBIDDEN);
        }

        $assigned = array_map(static fn (AssignedGallery $gallery): array => [
            'ride' => $gallery->ride->getTitle(),
            'url' => $objectRouter->generate($gallery->ride, 'caldera_criticalmass_photo_ride_list'),
            'count' => $gallery->photoCount,
        ], $galleryAutoAssigner->assign($user));

        return new JsonResponse([
            'assigned' => $assigned,
            'open' => count($assembler->photoGalleries($user)) + count($trackReviewAssembler->items($user)),
        ]);
    }

    private function statusResponse(string $status, string $message, int $httpStatus = Response::HTTP_OK): JsonResponse
    {
        return new JsonResponse(['status' => $status, 'message' => $message], $httpStatus);
    }
}
