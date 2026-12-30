<?php declare(strict_types=1);

namespace App\Criticalmass\Image\HiddenPhoto;

use App\Entity\Photo;
use App\Entity\User;
use App\Repository\PhotoRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Löscht die Bilddateien eines ausgeblendeten Fotos endgültig, samt Aufnahmeort und
 * EXIF-Angaben: von Hand durch die Administration (etwa auf einen Löschwunsch nach
 * Art. 17 DSGVO) oder nach Ablauf der Frist für entfernte Inhalte (#1713). Die
 * Datenbankzeile bleibt als „gelöscht“ stehen (Datensätze werden in der Produktion nie
 * entfernt); ohne Datei enthält sie kein Bild mehr.
 *
 * Dateien, deren Namen auch ein anderes, nicht gelöschtes Foto trägt, bleiben liegen.
 */
class PhotoFilePurger
{
    public function __construct(
        private readonly HiddenPhotoFileLocator $locator,
        private readonly EntityManagerInterface $entityManager,
        private readonly PhotoRepository $photoRepository,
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
        $removed = $this->removeFiles($photo, $complete);

        $photo->setEnabled(false);
        $photo->setDeleted(true);
        $photo->setHiddenByModeration(true);

        if ($complete) {
            $photo->clearCaptureData();
        }

        $this->entityManager->flush();

        $this->logger->notice('Photo files purged', [
            'photo' => $photo->getId(),
            'files' => $removed,
            'administrator' => $administrator->getId(),
        ]);

        return $removed;
    }

    /**
     * Nach Ablauf der Frist. Ließ sich eine Datei nicht löschen, bleibt das Foto
     * unerledigt und kommt beim nächsten Lauf wieder dran.
     *
     * @return int|null Anzahl gelöschter Dateien, null: unvollständig
     *
     * @throws \LogicException wenn das Foto noch sichtbar ist
     */
    public function purgeExpired(Photo $photo): ?int
    {
        $removed = $this->removeFiles($photo, $complete);

        if (!$complete) {
            return null;
        }

        $photo->clearCaptureData();
        $this->entityManager->flush();

        return $removed;
    }

    /**
     * @param-out bool $complete
     */
    private function removeFiles(Photo $photo, ?bool &$complete = null): int
    {
        if ($photo->isEnabled() && !$photo->isDeleted()) {
            throw new \LogicException('Only hidden photos can be purged.');
        }

        $complete = true;
        $removed = 0;
        $namesInUse = $this->photoRepository->findFileNamesUsedByOtherPhotos($photo);

        foreach ($this->locator->allFiles($photo) as $file) {
            if (\in_array(basename($file), $namesInUse, true)) {
                continue;
            }

            if (@unlink($file)) {
                ++$removed;
            } else {
                $complete = false;
                $this->logger->error('Photo file could not be removed', ['photo' => $photo->getId(), 'file' => $file]);
            }
        }

        return $removed;
    }
}
