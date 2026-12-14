<?php declare(strict_types=1);

namespace App\Criticalmass\PhotoImport\PhotoDecider;

use App\Entity\PhotoImportCandidate;
use App\Entity\Ride;

interface PhotoDeciderInterface
{
    /**
     * Suggests a ride for a gallery of photo candidates that share a capture date,
     * or null when no confident match exists (the gallery is then parked for manual
     * assignment in the review UI).
     *
     * @param list<PhotoImportCandidate> $candidates
     */
    public function decideForGallery(?\DateTime $galleryDate, array $candidates): ?Ride;

    /**
     * Die Tour, zu der die Galerie ohne Rückfrage gehört, oder null. Strenger als
     * decideForGallery(): Hier zählt nur, was den Nutzer selbst mit der Tour verbindet —
     * Fotos mit GPS nah am Treffpunkt, ein eigener Track oder eine zugesagte Teilnahme.
     * Dass an dem Tag nur eine Tour stattfand, reicht nicht.
     *
     * @param list<PhotoImportCandidate> $candidates
     */
    public function decideConfidently(?\DateTime $galleryDate, array $candidates): ?Ride;
}
