<?php declare(strict_types=1);

namespace App\Criticalmass\Image\PhotoManipulator\Storage;

use App\Criticalmass\Image\Orientation\ImageOrientation;
use App\Criticalmass\Image\PhotoManipulator\PhotoChangedException;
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
     * Das bisherige Bild bleibt nie unter seinem Namen liegen: Er stand in
     * oeffentlichen Adressen. Gibt es noch keine Sicherung des unbearbeiteten
     * Originals, wird es unter einem zufaelligen Namen dazu.
     *
     * Reihenfolge: erst kodieren und schreiben, dann die alten Fassungen
     * entfernen, dann den Namen speichern. Der
     * neue Name ist zufaellig und vor dem Flush fuer keine Zugriffspruefung
     * ladbar; scheitert das Schreiben, zeigt das Foto weiter auf die bisherige
     * Datei.
     *
     * Eingetragen wird der Name unter der Sperre des Fotos. Wurde es seit dem
     * Oeffnen geloescht, bleibt vom neuen Bild nichts uebrig.
     *
     * @throws PhotoChangedException
     */
    public function save(ManipulateablePhotoInterface $photo, ImageInterface $image): string
    {
        if (!$photo instanceof Photo) {
            throw new \InvalidArgumentException('Only photos can be stored.');
        }

        $formerName = (string) $photo->getImageName();
        $formerPath = (string) $this->uploaderHelper->asset($photo, 'imageFile');
        $formerBackupName = $photo->getBackupName();
        $formerUpdatedAt = $photo->getUpdatedAt();
        $formerDeleted = $photo->isDeleted();

        $content = $image->get('jpeg');
        $newName = sprintf('%s.jpg', bin2hex(random_bytes(16)));

        $this->filesystem->write($newName, $content);

        $newBackupName = null;

        try {
            $this->photoUpdater->update($photo, function (Photo $photo) use ($formerName, $formerPath, $formerDeleted, $newName, &$newBackupName): void {
                // Seit dem Oeffnen geloescht, endgueltig entfernt oder ersetzt: Das neue
                // Bild bliebe sonst neben den geloeschten Dateien liegen.
                if ($photo->isPurged() || $photo->getImageName() !== $formerName || ($photo->isDeleted() && !$formerDeleted)) {
                    throw new PhotoChangedException();
                }

                // Ohne Sicherung — oder wenn ihre Datei fehlt — wird das bisherige Bild
                // zur Sicherung des unbearbeiteten Originals. Im Altbestand traegt sie den
                // Namen des Bildes und zieht dann ebenfalls um.
                $backupName = $photo->getBackupName();

                if (!$backupName || $backupName === $formerName || !$this->fileExists($backupName)) {
                    $newBackupName = self::backupNameFor($formerName);
                    $this->filesystem->copy($formerName, $newBackupName);
                }

                // Die Fassungen unter dem bisherigen Namen zeigen den Stand von
                // vorher und liegen oeffentlich unter media/cache. Lassen sie sich
                // nicht entfernen, wird nichts gespeichert: Nach dem Flush kennte
                // kein Datensatz den alten Namen mehr, und ein neuer Versuch
                // raeumte sie nicht mehr weg.
                $this->photoCache->clearCachedPath($formerPath);

                if (null !== $newBackupName) {
                    $photo->setBackupName($newBackupName);
                }

                $photo->setImageName($newName);
                $photo->setUpdatedAt(new \DateTime());
            });
        } catch (\Throwable $exception) {
            if (!$exception instanceof PhotoChangedException) {
                $photo->setImageName($formerName);
                $photo->setBackupName($formerBackupName);
                $photo->setUpdatedAt($formerUpdatedAt);
            }

            $this->deleteQuietly($newName);

            if (null !== $newBackupName) {
                $this->deleteQuietly($newBackupName);
            }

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

        $this->removeSupersededImage($formerName, $formerPath);

        return $newName;
    }

    /**
     * Das abgeloeste Bild ist weder das aktuelle noch die Sicherung: Kein
     * Datensatz kennt die Datei mehr, das endgueltige Loeschen eines Fotos
     * faende sie also nicht. Die Sicherung des Originals liegt nachweislich vor.
     *
     * Mehrere Zeilen koennen denselben Dateinamen tragen; solange eine andere
     * ihn nennt, bleibt die Datei liegen.
     */
    private function removeSupersededImage(string $name, string $path): void
    {
        if ('' === $name) {
            return;
        }

        $repository = $this->registry->getManager()->getRepository(Photo::class);

        if (null !== $repository->findOneBy(['imageName' => $name]) || null !== $repository->findOneBy(['backupName' => $name])) {
            return;
        }

        $this->photoCache->clearPrivateRenditions($path);
        $this->deleteQuietly($name);
    }

    private static function backupNameFor(string $name): string
    {
        $extension = strtolower(pathinfo($name, \PATHINFO_EXTENSION));

        return sprintf('%s.%s', bin2hex(random_bytes(16)), 1 === preg_match('/^[a-z0-9]{1,5}$/', $extension) ? $extension : 'jpg');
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
