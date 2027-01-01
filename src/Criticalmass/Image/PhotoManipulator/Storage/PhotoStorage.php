<?php declare(strict_types=1);

namespace App\Criticalmass\Image\PhotoManipulator\Storage;

use App\Criticalmass\Image\Orientation\ImageOrientation;
use App\Criticalmass\Image\PhotoManipulator\PhotoInterface\ManipulateablePhotoInterface;
use App\Entity\Photo;
use Imagine\Image\ImageInterface;
use League\Flysystem\FilesystemException;

class PhotoStorage extends AbstractPhotoStorage
{
    public function exists(ManipulateablePhotoInterface $photo): bool
    {
        return $this->fileExists((string) $photo->getImageName());
    }

    public function open(ManipulateablePhotoInterface $photo): ImageInterface
    {
        $photoContent = $this->filesystem->read($this->getImageFilename($photo));

        // Derselbe Treiber wie LiipImagine (liip_imagine.driver).
        $image = $this->imagine->load($photoContent);

        // Gedreht und zensiert wird, was die Seite zeigt: das aufrechte Bild.
        // Bei schon bearbeiteten Fotos ist die Kennung veraltet.
        if ($photo instanceof Photo && $photo->isEdited()) {
            ImageOrientation::markUpright($image);
        } else {
            ImageOrientation::apply($image);
        }

        return $image;
    }

    /**
     * Jedes Speichern vergibt einen neuen Dateinamen: Die Fassungen unter
     * media/cache/<filter>/<name> liefert der Webserver mit langer Cache-Dauer
     * aus, unter dem alten Namen saehen Browser also weiter das Bild von
     * vorher.
     *
     * Reihenfolge: erst kodieren und schreiben, dann die alten Fassungen
     * entfernen, dann den Namen speichern. Der
     * neue Name ist zufaellig und vor dem Flush fuer keine Zugriffspruefung
     * ladbar; scheitert das Schreiben, zeigt das Foto weiter auf die bisherige
     * Datei.
     */
    public function save(ManipulateablePhotoInterface $photo, ImageInterface $image): string
    {
        $formerName = (string) $photo->getImageName();
        $formerPath = (string) $this->uploaderHelper->asset($photo, 'imageFile');
        $formerBackupName = $photo->getBackupName();
        $formerUpdatedAt = $photo instanceof Photo ? $photo->getUpdatedAt() : null;

        $content = $image->get('jpeg');
        $newName = sprintf('%s.jpg', bin2hex(random_bytes(16)));

        $this->filesystem->write($newName, $content);

        // Ohne Sicherung — oder wenn ihre Datei fehlt — wird das bisherige Bild
        // zur Sicherung des unbearbeiteten Originals.
        $formerBecomesBackup = !$formerBackupName || !$this->fileExists($formerBackupName);

        try {
            // Die Fassungen unter dem bisherigen Namen zeigen den Stand von
            // vorher und liegen oeffentlich unter media/cache. Lassen sie sich
            // nicht entfernen, wird nichts gespeichert: Nach dem Flush kennte
            // kein Datensatz den alten Namen mehr, und ein neuer Versuch
            // raeumte sie nicht mehr weg.
            $this->photoCache->clearCachedPath($formerPath);

            if ($formerBecomesBackup) {
                $photo->setBackupName($formerName);
            }

            $photo->setImageName($newName);

            if ($photo instanceof Photo) {
                $photo->setUpdatedAt(new \DateTime());
            }

            $this->registry->getManager()->flush();
        } catch (\Throwable $exception) {
            $photo->setImageName($formerName);
            $photo->setBackupName($formerBackupName);

            if ($photo instanceof Photo) {
                $photo->setUpdatedAt($formerUpdatedAt);
            }

            $this->deleteQuietly($newName);

            throw $exception;
        }

        // Bis zum Flush bestand der alte Name die Zugriffspruefung, eine
        // Fassung kann also inzwischen neu entstanden sein. Ab hier ohne
        // Ausnahme: Das Foto ist gespeichert, und was sich nicht loeschen
        // laesst, wird aus dem oeffentlichen Verzeichnis verschoben.
        $this->photoCache->removeStaleRenditions($formerPath);

        $this->photoCache->recachePhoto($photo);

        // Ein Resolve-Aufruf, der die Zugriffspruefung noch vor dem Flush
        // bestanden hat, kann seine Fassung erst nach dem Loeschen ablegen —
        // ein weiteres Loeschen raeumt den Nachzuegler weg.
        $this->photoCache->removeStaleRenditions($formerPath);

        if (!$formerBecomesBackup && $formerName !== $formerBackupName && '' !== $formerName) {
            $this->removeSupersededImage($formerName, $formerPath);
        }

        return $newName;
    }

    /**
     * Das abgeloeste Bild ist weder das aktuelle noch die Sicherung: Kein
     * Datensatz kennt die Datei mehr, das endgueltige Loeschen eines Fotos
     * faende sie also nicht. Die Sicherung des Originals liegt nachweislich vor
     * (sonst waere der bisherige Name selbst zur Sicherung geworden).
     *
     * Mehrere Zeilen koennen denselben Dateinamen tragen; solange eine andere
     * ihn nennt, bleibt die Datei liegen.
     */
    private function removeSupersededImage(string $name, string $path): void
    {
        $repository = $this->registry->getManager()->getRepository(Photo::class);

        if (null !== $repository->findOneBy(['imageName' => $name]) || null !== $repository->findOneBy(['backupName' => $name])) {
            return;
        }

        $this->photoCache->clearPrivateRenditions($path);
        $this->deleteQuietly($name);
    }

    private function fileExists(string $name): bool
    {
        if ('' === $name || basename($name) !== $name) {
            return false;
        }

        try {
            return $this->filesystem->fileExists($name);
        } catch (FilesystemException) {
            return false;
        }
    }

    private function deleteQuietly(string $name): void
    {
        if ('' === $name || basename($name) !== $name) {
            return;
        }

        try {
            $this->filesystem->delete($name);
        } catch (FilesystemException) {
            // Das Bild ist gespeichert; eine liegen gebliebene Datei aendert daran nichts.
        }
    }

    protected function getImageFilename(ManipulateablePhotoInterface $photo): string
    {
        $filename = $this->uploaderHelper->asset($photo, 'imageFile');

        // todo: This is a quick fix until filesystem configuration is fixed
        $filename = str_replace('/photos/', '/', $filename);

        return $filename;
    }
}
