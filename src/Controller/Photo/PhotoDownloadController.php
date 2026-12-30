<?php declare(strict_types=1);

namespace App\Controller\Photo;

use App\Controller\AbstractController;
use App\Entity\Photo;
use App\Entity\User;
use Flagception\Bundle\FlagceptionBundle\Attribute\Feature;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Vich\UploaderBundle\Templating\Helper\UploaderHelper;

#[Feature('photos')]
class PhotoDownloadController extends AbstractController
{
    #[Route('/photo/{id}/download', requirements: ['id' => '\d+'], name: 'caldera_criticalmass_photo_download', priority: 180)]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function downloadAction(
        UploaderHelper $uploaderHelper,
        Photo $photo,
        string $uploadDestinationPhoto
    ): BinaryFileResponse {
        $user = $this->getUser();
        $isOwner = $user instanceof User && $photo->getUser()?->getId() === $user->getId();

        if (!$isOwner && !$this->isGranted('ROLE_PHOTO_DOWNLOAD')) {
            throw $this->createAccessDeniedException();
        }

        if (!$photo->isEnabled() || $photo->isDeleted()) {
            throw $this->createAccessDeniedException();
        }

        $ride = $photo->getRide();

        if ($ride && $ride->getRestrictedPhotoAccess() && !$this->getUser()) {
            throw $this->createAccessDeniedException();
        }

        $filename = sprintf('%s%s', $uploadDestinationPhoto, $uploaderHelper->asset($photo));

        $response = new BinaryFileResponse($filename);

        $downloadFilename = str_replace(["\r", "\n"], ' ', sprintf(
            'criticalmass_%s_%s.jpg',
            $photo->getCity()->getMainSlugString(),
            $photo->getRide()?->getDateTime()?->format('Y-m-d') ?? $photo->getId()
        ));

        $response->setContentDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            $downloadFilename
        );

        return $response;
    }
}
