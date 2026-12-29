<?php declare(strict_types=1);

namespace App\Controller\Photo;

use App\Controller\AbstractController;
use App\Criticalmass\Image\PhotoUploader\PhotoUploaderInterface;
use App\Criticalmass\Upload\Quota\UploadQuota;
use App\Entity\Photo;
use App\Entity\Ride;
use App\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use App\Form\Type\LegacyPhotoUploadType;
use Flagception\Bundle\FlagceptionBundle\Attribute\Feature;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Feature('photos')]
class LegacyPhotoUploadController extends AbstractController
{
    #[IsGranted('ROLE_USER')]
    #[Route(
        '/{citySlug}/{rideIdentifier}/addphoto-legacy',
        name: 'caldera_criticalmass_gallery_legacy_photos_upload_ride',
        priority: 170
    )]
    public function uploadAction(Request $request, Ride $ride, PhotoUploaderInterface $photoUploader, #[Target] RateLimiterFactoryInterface $uploadLimiter, UploadQuota $uploadQuota, ?UserInterface $user = null): Response
    {
        if (Request::METHOD_POST === $request->getMethod()) {
            // Derselbe Begrenzer wie /addphoto, /addtrack und /upload/file (Fund F35).
            $key = $user instanceof User ? 'user-' . $user->getId() : 'user-' . $user?->getUserIdentifier();

            if (!$uploadLimiter->create($key)->consume()->isAccepted()) {
                return new Response('Zu viele Uploads in kurzer Zeit. Bitte warte einen Moment.', Response::HTTP_TOO_MANY_REQUESTS);
            }

            return $this->uploadPostAction($request, $ride, $photoUploader, $uploadQuota, $user);
        } else {
            return $this->uploadGetAction($request, $ride, $photoUploader, $user);
        }
    }

    protected function uploadGetAction(Request $request, Ride $ride, PhotoUploaderInterface $photoUploader, ?UserInterface $user = null, ?FormInterface $form = null): Response
    {
        $form ??= $this->createForm(LegacyPhotoUploadType::class, new Photo());

        return $this->render('PhotoUpload/legacy.html.twig', [
            'ride' => $ride,
            'form' => $form->createView(),
        ]);
    }

    protected function uploadPostAction(Request $request, Ride $ride, PhotoUploaderInterface $photoUploader, UploadQuota $uploadQuota, ?UserInterface $user = null): Response
    {
        $form = $this->createForm(LegacyPhotoUploadType::class, new Photo());
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var Photo $photo */
            $photo = $form->getData();
            $uploadedFile = $photo->getImageFile();

            if ($uploadedFile instanceof UploadedFile) {
                $bytes = (int) $uploadedFile->getSize();

                if ($user instanceof User && $uploadQuota->isExhausted($user, $bytes)) {
                    return new Response(UploadQuota::MESSAGE_EXHAUSTED, Response::HTTP_TOO_MANY_REQUESTS);
                }

                $photoUploader
                    ->setRide($ride)
                    ->setUser($user)
                    ->addUploadedFile($uploadedFile);

                if ($user instanceof User) {
                    $uploadQuota->record($user, $bytes);
                }
            }
        }

        // Ein abgelehntes Foto (zu gross, kein Bild) zeigt das abgeschickte
        // Formular samt Fehler; vorher kam still ein leeres Formular zurueck.
        if ($form->isSubmitted() && !$form->isValid()) {
            $form->getData()?->setImageFile(null);

            $response = $this->uploadGetAction($request, $ride, $photoUploader, $user, $form);
            $response->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);

            return $response;
        }

        return $this->uploadGetAction($request, $ride, $photoUploader, $user);
    }
}
