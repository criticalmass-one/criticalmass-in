<?php declare(strict_types=1);

namespace App\Criticalmass\Imagine\DataLoader\AccessPolicy;

use App\Entity\Photo;
use App\Repository\PhotoRepository;

/**
 * Welche Dateien des Fotospeichers die Galerie-Filter rendern duerfen.
 *
 * - Nur der aktuelle imageName eines Fotos. Die Sicherung des unbearbeiteten
 *   Originals (backupName) ist nie darunter, ebenso keine verwaisten Dateien.
 * - Nur oeffentliche Fotos (Photo::isPubliclyVisible()): aktiv, nicht
 *   geloescht, Tour ohne eingeschraenkten Fotozugriff.
 *
 * Auch nicht fuer Eigentuemer oder Administratoren: Liip legt jede Fassung
 * unter public/media/cache ab, und dort liefert nginx sie ohne Rueckfrage an
 * jeden aus. Eine Vorschau eines deaktivierten Fotos fuer seinen Eigentuemer
 * waere damit sofort oeffentlich (F16, F27). Nicht oeffentliche Fotos zeigt
 * PrivatePhotoImageController aus einem Verzeichnis ausserhalb von public/.
 */
final class PhotoImageAccessPolicy implements ImageAccessPolicyInterface
{
    private const int MAX_CANDIDATES = 5;

    public function __construct(
        private readonly PhotoRepository $photoRepository,
    ) {
    }

    public function isLoadable(string $name): bool
    {
        /** @var list<Photo> $photos */
        $photos = $this->photoRepository->findBy(['imageName' => $name], null, self::MAX_CANDIDATES);

        foreach ($photos as $photo) {
            if ($photo->isPubliclyVisible()) {
                return true;
            }
        }

        return false;
    }
}
