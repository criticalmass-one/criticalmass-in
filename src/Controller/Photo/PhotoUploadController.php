<?php declare(strict_types=1);

namespace App\Controller\Photo;

use App\Criticalmass\Image\PhotoUploader\PhotoUploaderInterface;
use App\Controller\AbstractController;
use App\Criticalmass\Upload\Quota\UploadQuota;
use App\Entity\Ride;
use App\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Flagception\Bundle\FlagceptionBundle\Attribute\Feature;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Feature('photos')]
class PhotoUploadController extends AbstractController
{
    #[IsGranted('ROLE_USER')]
    #[Route('/{citySlug}/{rideIdentifier}/addphoto', name: 'caldera_criticalmass_gallery_photos_upload_ride', priority: 170)]
    public function uploadAction(
        Request $request,
        Ride $ride,
        PhotoUploaderInterface $photoUploader,
        #[Target] RateLimiterFactoryInterface $uploadLimiter,
        UploadQuota $uploadQuota,
        ?UserInterface $user = null
    ): Response {
        if (Request::METHOD_POST === $request->getMethod()) {
            // Derselbe Begrenzer wie /upload/file und /addtrack (Fund F35): Jedes Foto
            // belegt Platz und wird von Liip in mehreren Fassungen berechnet.
            if (!$this->uploadAllowed($uploadLimiter, $user)) {
                return new Response('Zu viele Uploads in kurzer Zeit. Bitte warte einen Moment.', Response::HTTP_TOO_MANY_REQUESTS);
            }

            return $this->uploadPostAction($request, $ride, $photoUploader, $uploadQuota, $user);
        }

        return $this->uploadGetAction($request, $ride, $photoUploader, $user);
    }

    protected function uploadGetAction(
        Request $request,
        Ride $ride,
        PhotoUploaderInterface $photoUploader,
        ?UserInterface $user = null
    ): Response {
        return $this->render('PhotoUpload/upload.html.twig', [
            'ride' => $ride,
        ]);
    }

    protected function uploadPostAction(
        Request $request,
        Ride $ride,
        PhotoUploaderInterface $photoUploader,
        UploadQuota $uploadQuota,
        ?UserInterface $user = null
    ): Response {
        if (!$this->isCsrfTokenValid('photo_upload', $request->request->get('_token'))) {
            return new Response('Invalid CSRF token.', Response::HTTP_FORBIDDEN);
        }

        /** @var UploadedFile $uploadedFile */
        $uploadedFile = $request->files->get('file');

        if ($uploadedFile instanceof UploadedFile) {
            $allowedMimeTypes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

            if (!in_array($uploadedFile->getMimeType(), $allowedMimeTypes, true)) {
                return new Response('Invalid file type. Only JPEG, PNG, GIF, and WebP images are allowed.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $bytes = (int) $uploadedFile->getSize();

            if ($user instanceof User && $uploadQuota->isExhausted($user, $bytes)) {
                return new Response(UploadQuota::MESSAGE_EXHAUSTED, Response::HTTP_TOO_MANY_REQUESTS);
            }

            try {
                $photoUploader
                    ->setRide($ride)
                    ->setUser($user)
                    ->addUploadedFile($uploadedFile);
            } catch (\InvalidArgumentException $exception) {
                // Zu gross, zu viele Einzelbilder oder kein Rasterbild (Fund G2).
                return new Response($exception->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            if ($user instanceof User) {
                $uploadQuota->record($user, $bytes);
            }

            return new Response('Success', Response::HTTP_OK);
        }

        return new Response('', Response::HTTP_FORBIDDEN);
    }

    private function uploadAllowed(RateLimiterFactoryInterface $uploadLimiter, ?UserInterface $user): bool
    {
        $key = $user instanceof User ? 'user-' . $user->getId() : 'user-' . $user?->getUserIdentifier();

        return $uploadLimiter->create($key)->consume()->isAccepted();
    }
}
