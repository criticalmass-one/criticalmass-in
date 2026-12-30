<?php declare(strict_types=1);

namespace App\Criticalmass\Image\PhotoGps;

use App\Criticalmass\Geo\GpxService\GpxServiceInterface;
use App\Entity\Photo;
use App\Entity\Track;
use App\Repository\PhotoRepository;
use App\Repository\TrackRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Entfernt Fotopositionen, die aus einem nicht mehr oeffentlichen Teil eines Tracks
 * stammen: Fotos ohne GPS-Angabe bekommen beim Hochladen die Stelle des naechsten
 * Trackpunkts ({@see PhotoGps}).
 *
 * Woher eine Position stammt, steht nirgends. Erkannt wird sie daran, dass sie genau
 * auf einem Punkt der Trackdatei liegt; Orte aus der Kamera oder von Hand gesetzte tun
 * das praktisch nie und bleiben. Zeigt ein anderer sichtbarer Track desselben Kontos
 * zur selben Tour die Stelle weiterhin, bleibt sie ebenfalls.
 *
 * Wird ein Track wieder eingeblendet oder erweitert, kommt keine Position zurueck: Es
 * ist nicht zu erkennen, ob jemand sie selbst entfernt hat.
 */
class TrackPositionWithdrawal
{
    public function __construct(
        private readonly GpxServiceInterface $gpxService,
        private readonly PhotoRepository $photoRepository,
        private readonly TrackRepository $trackRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** @return int Anzahl der Fotos, die ihre Position verloren haben */
    public function withdraw(Track $track): int
    {
        $photos = $this->affectedPhotos($track);

        foreach ($photos as $photo) {
            $photo
                ->setLatitude(null)
                ->setLongitude(null);
        }

        if ([] !== $photos) {
            $this->entityManager->flush();
        }

        return \count($photos);
    }

    /** @return array<int, Photo> */
    public function affectedPhotos(Track $track): array
    {
        $user = $track->getUser();
        $ride = $track->getRide();

        if (null === $user || null === $ride || null === $track->getTrackFilename()) {
            return [];
        }

        $photos = [];
        $positions = [];

        foreach ($this->photoRepository->findPositionedByUserAndRide($user, $ride) as $photo) {
            if ($photo->hasCoordinates()) {
                $photos[(int) $photo->getId()] = $photo;
                $positions[(int) $photo->getId()] = ['latitude' => (float) $photo->getLatitude(), 'longitude' => (float) $photo->getLongitude()];
            }
        }

        if ([] === $photos) {
            return [];
        }

        $visible = $track->getEnabled() && !$track->getDeleted();
        $withdrawn = array_filter($this->matches($track, $positions), static fn (bool $inRange): bool => !$visible || !$inRange);

        foreach ($this->trackRepository->findVisibleByUserAndRide($user, $ride) as $other) {
            if ([] === $withdrawn) {
                break;
            }

            if ($other->getId() !== $track->getId()) {
                $withdrawn = array_diff_key($withdrawn, array_filter($this->matches($other, array_intersect_key($positions, $withdrawn))));
            }
        }

        return array_intersect_key($photos, $withdrawn);
    }

    /**
     * @param array<int, array{latitude: float, longitude: float}> $positions
     *
     * @return array<int, bool>
     */
    private function matches(Track $track, array $positions): array
    {
        try {
            return $this->gpxService->matchPositions($track, $positions);
        } catch (\Throwable $exception) {
            // Ohne lesbare Datei laesst sich nichts vergleichen. Das Ausblenden selbst
            // ist gespeichert und soll daran nicht scheitern.
            $this->logger->warning('Photo positions could not be compared with a track', ['track' => $track->getId(), 'reason' => $exception::class]);

            return [];
        }
    }
}
