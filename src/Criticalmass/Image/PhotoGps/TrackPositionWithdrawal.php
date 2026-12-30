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
 * das praktisch nie und bleiben.
 *
 * Zeigt ein anderer sichtbarer Track desselben Kontos zur selben Tour die Stelle
 * weiterhin, wechselt das Foto auf dessen naechsten Punkt. So behalten Fotos ihren Ort,
 * wenn eine eigene Datei den Strava-Track derselben Fahrt ersetzt, und folgen danach
 * dem neuen Track.
 *
 * Wird ein Track wieder eingeblendet oder erweitert, kommt keine Position zurueck: Es
 * ist nicht zu erkennen, ob jemand sie selbst entfernt hat.
 */
class TrackPositionWithdrawal
{
    /** Zwei Aufzeichnungen derselben Fahrt weichen einige Meter voneinander ab. */
    private const float SAME_PLACE_METERS = 25.0;

    public function __construct(
        private readonly GpxServiceInterface $gpxService,
        private readonly PhotoRepository $photoRepository,
        private readonly TrackRepository $trackRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** @return int Anzahl der geaenderten Fotos */
    public function withdraw(Track $track): int
    {
        $changes = $this->changes($track);

        foreach ($changes as ['photo' => $photo, 'position' => $position]) {
            $photo
                ->setLatitude($position['latitude'] ?? null)
                ->setLongitude($position['longitude'] ?? null);

            if (null === $position) {
                // Die Ortsangabe im Text wurde frueher aus der Position bestimmt.
                $photo->setLocation(null);
            }
        }

        if ([] !== $changes) {
            $this->entityManager->flush();
        }

        return \count($changes);
    }

    /** @return array<int, array{photo: Photo, position: array{latitude: float, longitude: float}|null}> je Foto die neue Position, null ohne */
    public function changes(Track $track): array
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
        $matches = $this->compare($track, fn (): array => $this->gpxService->matchPositions($track, $positions));
        $withdrawn = array_intersect_key($positions, array_filter($matches, static fn (bool $inRange): bool => !$visible || !$inRange));
        $changes = [];

        foreach ($this->trackRepository->findVisibleByUserAndRide($user, $ride) as $other) {
            if ([] === $withdrawn) {
                break;
            }

            if ($other->getId() === $track->getId()) {
                continue;
            }

            foreach ($this->compare($other, fn (): array => $this->gpxService->nearestPositions($other, $withdrawn, self::SAME_PLACE_METERS)) as $id => $position) {
                if (!self::isSamePosition($position, $withdrawn[$id])) {
                    $changes[$id] = ['photo' => $photos[$id], 'position' => $position];
                }

                unset($withdrawn[$id]);
            }
        }

        foreach (array_keys($withdrawn) as $id) {
            $changes[$id] = ['photo' => $photos[$id], 'position' => null];
        }

        return $changes;
    }

    /**
     * @param array{latitude: float, longitude: float} $one
     * @param array{latitude: float, longitude: float} $other
     */
    private static function isSamePosition(array $one, array $other): bool
    {
        return abs($one['latitude'] - $other['latitude']) < 0.000001 && abs($one['longitude'] - $other['longitude']) < 0.000001;
    }

    /**
     * @template T
     *
     * @param \Closure(): array<int, T> $comparison
     *
     * @return array<int, T>
     */
    private function compare(Track $track, \Closure $comparison): array
    {
        try {
            return $comparison();
        } catch (\Throwable $exception) {
            // Ohne lesbare Datei laesst sich nichts vergleichen. Das Ausblenden selbst
            // ist gespeichert und soll daran nicht scheitern.
            $this->logger->warning('Photo positions could not be compared with a track', ['track' => $track->getId(), 'reason' => $exception::class]);

            return [];
        }
    }
}
