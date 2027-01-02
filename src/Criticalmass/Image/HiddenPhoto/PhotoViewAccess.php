<?php declare(strict_types=1);

namespace App\Criticalmass\Image\HiddenPhoto;

use App\Criticalmass\Visibility\ContentPlace;
use App\Entity\Photo;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationCredentialsNotFoundException;

/**
 * Wer ein Foto ansehen darf — fuer alle Wege, die es nicht oeffentlich
 * ausliefern (private Bildroute, Kommentarformular).
 *
 * - Oeffentliche Fotos: jeder.
 * - Tour mit eingeschraenktem Fotozugriff: jede angemeldete Person.
 * - Deaktiviert oder aus einer abgeschalteten Stadt: wer das Foto bearbeiten darf (Eigentuemer, Administratoren).
 * - Geloescht: nur Administratoren.
 */
class PhotoViewAccess
{
    public function __construct(
        private readonly AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    public function mayView(Photo $photo): bool
    {
        if ($photo->isDeleted()) {
            return $this->isGranted('ROLE_ADMIN');
        }

        if (!$photo->isEnabled() || !ContentPlace::isOpen($photo)) {
            return $this->isGranted('edit', $photo);
        }

        if ($photo->getRide()?->getRestrictedPhotoAccess()) {
            return $this->isGranted('IS_AUTHENTICATED');
        }

        return true;
    }

    private function isGranted(string $attribute, mixed $subject = null): bool
    {
        try {
            return $this->authorizationChecker->isGranted($attribute, $subject);
        } catch (AuthenticationCredentialsNotFoundException) {
            return false;
        }
    }
}
