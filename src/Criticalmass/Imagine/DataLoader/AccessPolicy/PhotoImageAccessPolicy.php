<?php declare(strict_types=1);

namespace App\Criticalmass\Imagine\DataLoader\AccessPolicy;

use App\Entity\Photo;
use App\Repository\PhotoRepository;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationCredentialsNotFoundException;

/**
 * Welche Dateien des Fotospeichers die Galerie-Filter rendern duerfen.
 *
 * - Nur der aktuelle imageName eines Fotos. Die Sicherung des unbearbeiteten
 *   Originals (backupName) ist nie darunter, ebenso keine verwaisten Dateien.
 * - Aktive, nicht geloeschte Fotos fuer jeden.
 * - Deaktivierte Fotos nur fuer die, die das Foto bearbeiten duerfen
 *   (Eigentuemer, Administratoren, PhotoVoter::canEdit): Deren Verwaltung zeigt
 *   sie als Vorschaubild, auch bevor eine Fassung im Cache liegt.
 * - Geloeschte Fotos nie. Ihre Dateien liegen ohnehin ausserhalb von public/
 *   und werden Administratoren ueber den HiddenPhotoController gezeigt.
 */
final class PhotoImageAccessPolicy implements ImageAccessPolicyInterface
{
    private const int MAX_CANDIDATES = 5;

    public function __construct(
        private readonly PhotoRepository $photoRepository,
        private readonly AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    public function isLoadable(string $name): bool
    {
        /** @var list<Photo> $photos */
        $photos = $this->photoRepository->findBy(['imageName' => $name], null, self::MAX_CANDIDATES);

        foreach ($photos as $photo) {
            if ($photo->isDeleted()) {
                continue;
            }

            if ($photo->isEnabled()) {
                return true;
            }

            if ($this->mayEdit($photo)) {
                return true;
            }
        }

        return false;
    }

    private function mayEdit(Photo $photo): bool
    {
        try {
            return $this->authorizationChecker->isGranted('edit', $photo);
        } catch (AuthenticationCredentialsNotFoundException) {
            // Ohne Firewall (Konsole, Cache-Aufwaermen) gibt es keinen Nutzer.
            return false;
        }
    }
}
