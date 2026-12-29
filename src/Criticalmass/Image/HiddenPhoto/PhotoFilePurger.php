<?php declare(strict_types=1);

namespace App\Criticalmass\Image\HiddenPhoto;

use App\Entity\Photo;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Löscht die Bilddateien eines ausgeblendeten Fotos endgültig — etwa auf einen
 * Löschwunsch nach Art. 17 DSGVO. Die Datenbankzeile bleibt als „gelöscht“
 * stehen (Datensätze werden in der Produktion nie entfernt); ohne Datei
 * enthält sie kein Bild mehr.
 */
class PhotoFilePurger
{
    public function __construct(
        private readonly HiddenPhotoFileLocator $locator,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return int Anzahl gelöschter Dateien
     *
     * @throws \LogicException wenn das Foto noch sichtbar ist
     */
    public function purge(Photo $photo, User $administrator): int
    {
        if ($photo->isEnabled() && !$photo->isDeleted()) {
            throw new \LogicException('Only hidden photos can be purged.');
        }

        $removed = 0;

        foreach ($this->locator->allFiles($photo) as $file) {
            if (@unlink($file)) {
                ++$removed;
            } else {
                $this->logger->error('Photo file could not be removed', ['photo' => $photo->getId(), 'file' => $file]);
            }
        }

        $photo->setEnabled(false);
        $photo->setDeleted(true);
        $photo->setHiddenByModeration(true);
        $this->entityManager->flush();

        $this->logger->notice('Photo files purged', [
            'photo' => $photo->getId(),
            'files' => $removed,
            'administrator' => $administrator->getId(),
        ]);

        return $removed;
    }
}
