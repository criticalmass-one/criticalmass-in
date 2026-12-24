<?php declare(strict_types=1);

namespace App\Controller\Upload;

use App\Controller\AbstractController;
use App\Criticalmass\Upload\RideUploaderInterface;
use App\Entity\Ride;
use App\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Upload direkt auf der Tourseite: Fotos und Tracks werden auf die Seite gezogen (oder über
 * den Knopf gewählt), je Datei einzeln hierher geschickt und fest an diese Tour gehängt.
 * Anders als beim gemeinsamen Upload (/upload) gibt es keine Zuordnung und keine Prüfseite.
 */
class RideUploadController extends AbstractController
{
    public const CSRF_TOKEN_ID = 'ride_upload';

    #[IsGranted('ROLE_USER')]
    #[Route('/{citySlug}/{rideIdentifier}/upload', name: 'caldera_criticalmass_ride_upload', methods: ['POST'], priority: 270)]
    public function uploadAction(
        Request $request,
        Ride $ride,
        RideUploaderInterface $rideUploader,
        #[Target] RateLimiterFactoryInterface $uploadLimiter,
        #[CurrentUser] ?User $user = null,
    ): JsonResponse {
        if (!$this->isCsrfTokenValid(self::CSRF_TOKEN_ID, (string) $request->request->get('_token'))) {
            return $this->error('Ungültiges Sicherheits-Token — bitte lade die Seite neu.', Response::HTTP_FORBIDDEN);
        }

        if (!$user instanceof User) {
            return $this->error('Bitte melde dich an, um Dateien hochzuladen.', Response::HTTP_FORBIDDEN);
        }

        if (false === $uploadLimiter->create('user-' . $user->getId())->consume()->isAccepted()) {
            return $this->error('Zu viele Uploads in kurzer Zeit. Bitte warte einen Moment.', Response::HTTP_TOO_MANY_REQUESTS);
        }

        $uploadedFile = $request->files->get('file');

        if (!$uploadedFile instanceof UploadedFile) {
            return $this->error('Es wurde keine Datei übertragen.', Response::HTTP_BAD_REQUEST);
        }

        // Jenseits von upload_max_filesize kommt keine temporäre Datei an; Symfony kennt den Grund.
        if (!$uploadedFile->isValid()) {
            return $this->error($uploadedFile->getErrorMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $result = $rideUploader->upload(
                $uploadedFile->getPathname(),
                $uploadedFile->getClientOriginalName(),
                $user,
                $ride,
            );
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return new JsonResponse([
            'status' => $result->status,
            'kind' => $result->kind,
            'message' => $result->message,
        ]);
    }

    private function error(string $message, int $httpStatus): JsonResponse
    {
        return new JsonResponse(['status' => 'error', 'message' => $message], $httpStatus);
    }
}
