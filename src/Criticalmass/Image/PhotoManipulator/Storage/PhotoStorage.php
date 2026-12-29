<?php declare(strict_types=1);

namespace App\Criticalmass\Image\PhotoManipulator\Storage;

use App\Criticalmass\Image\PhotoManipulator\PhotoInterface\ManipulateablePhotoInterface;
use Imagine\Image\ImageInterface;

class PhotoStorage extends AbstractPhotoStorage
{
    public function open(ManipulateablePhotoInterface $photo): ImageInterface
    {
        $photoContent = $this->filesystem->read($this->getImageFilename($photo));

        // Derselbe Treiber wie LiipImagine (liip_imagine.driver).
        return $this->imagine->load($photoContent);
    }

    public function save(ManipulateablePhotoInterface $photo, ImageInterface $image): string
    {
        $formerPath = null;

        if (!$photo->getBackupName()) {
            $newFilename = sprintf('%s.jpg', bin2hex(random_bytes(16)));

            // Die Liip-Fassungen unter dem bisherigen Namen zeigen das
            // unbearbeitete Original und liegen oeffentlich unter
            // media/cache/<filter>/<name>, wo nginx sie ohne Rueckfrage
            // ausliefert. Sie muessen weg, bevor der Name zur Sicherung wird —
            // sonst bliebe ein zensiertes Gesicht dort weiter sichtbar.
            $formerPath = (string) $this->uploaderHelper->asset($photo, 'imageFile');
            $this->photoCache->clearImageCache($photo);

            $photo->setBackupName($photo->getImageName());

            $photo->setImageName($newFilename);

            $this->registry->getManager()->flush();
        }

        $filename = $this->getImageFilename($photo);

        $this->filesystem->write($filename, $image->get('jpeg'));

        $this->photoCache->recachePhoto($photo);

        if (null !== $formerPath) {
            // Ein Resolve-Aufruf, der die Zugriffspruefung noch vor dem Flush
            // bestanden hat, kann seine Fassung des Originals erst nach dem
            // ersten Loeschen ablegen. Seit dem Flush lehnt die Pruefung den
            // alten Namen ab, es kann also keine neue Fassung mehr entstehen —
            // ein zweites Loeschen nach Schreiben und Aufwaermen raeumt den
            // Nachzuegler weg.
            $this->photoCache->clearCachedPath($formerPath);
        }

        return $filename;
    }

    protected function getImageFilename(ManipulateablePhotoInterface $photo): string
    {
        $filename = $this->uploaderHelper->asset($photo, 'imageFile');

        // todo: This is a quick fix until filesystem configuration is fixed
        $filename = str_replace('/photos/', '/', $filename);
        
        return $filename;
    }
}
