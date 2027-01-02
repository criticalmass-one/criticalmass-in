<?php declare(strict_types=1);

namespace App\EventListener;

use App\Criticalmass\Image\HiddenPhoto\HiddenPhotoCache;
use App\Criticalmass\Image\HiddenPhoto\PublicPhotoImages;
use App\Criticalmass\Imagine\Rendition\ClosedPlaceImages;
use App\Entity\City;
use App\Entity\Photo;
use App\Entity\Ride;
use App\Repository\PhotoRepository;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Raeumt die oeffentlichen Liip-Fassungen eines Fotos weg, sobald es nicht
 * mehr oeffentlich ist, und holt sie zurueck, wenn es wieder oeffentlich wird.
 *
 * Bewusst an Doctrine statt an einzelne Controller gehaengt: Fotos werden
 * ueber die Fotoverwaltung, die Moderation, die API, MCP-Werkzeuge und
 * Konsolenbefehle ein- und ausgeblendet. Jeder Weg setzt nur Flags und ruft
 * flush() — genau dort greift dieser Listener, auch fuer kuenftige Wege (F16).
 *
 * Ein Resolve-Aufruf, der die Zugriffspruefung kurz vor dem Flush bestanden
 * hat, kann seine Fassung erst nach dem Verschieben ablegen. Deshalb laeuft
 * fuer ausgeblendete Fotos nach dem Senden der Antwort ein zweiter Durchgang.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
#[AsEventListener(event: KernelEvents::TERMINATE, method: 'sweepAgain')]
#[AsEventListener(event: ConsoleEvents::TERMINATE, method: 'sweepAgain')]
class PhotoVisibilityListener
{
    private const array PHOTO_FIELDS = ['enabled', 'deleted', 'ride', 'imageName', 'backupName', 'user', 'blurredWithoutOwner'];

    /** @var array<int, Photo> */
    private array $pending = [];

    /** @var array<int, Photo> */
    private array $concealed = [];

    /** @var array<int, City> */
    private array $switchedCities = [];

    /** @var array<int, Ride> Touren, deren Stadt gewechselt hat */
    private array $movedRides = [];

    public function __construct(
        private readonly HiddenPhotoCache $hiddenPhotoCache,
        private readonly PhotoRepository $photoRepository,
        private readonly LoggerInterface $logger,
        private readonly ClosedPlaceImages $closedPlaceImages,
        private readonly PublicPhotoImages $publicPhotoImages,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $unitOfWork = $args->getObjectManager()->getUnitOfWork();

        foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
            if ($entity instanceof Photo && null !== $entity->getId()) {
                $changeSet = $unitOfWork->getEntityChangeSet($entity);

                if ([] !== array_intersect(self::PHOTO_FIELDS, array_keys($changeSet))) {
                    $this->pending[spl_object_id($entity)] = $entity;
                }
            }

            if ($entity instanceof Ride && [] !== array_intersect(['restrictedPhotoAccess', 'city'], array_keys($unitOfWork->getEntityChangeSet($entity)))) {
                foreach ($entity->getPhotos() as $photo) {
                    if ($photo instanceof Photo) {
                        $this->pending[spl_object_id($photo)] = $photo;
                    }
                }
            }

            if ($entity instanceof Ride && array_key_exists('city', $unitOfWork->getEntityChangeSet($entity))) {
                $this->movedRides[(int) $entity->getId()] = $entity;
            }

            if ($entity instanceof City && array_key_exists('enabled', $unitOfWork->getEntityChangeSet($entity))) {
                $this->switchedCities[(int) $entity->getId()] = $entity;
            }
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        $photos = $this->pending;
        $this->pending = [];

        foreach ($photos as $key => $photo) {
            $this->apply($photo);

            if (!$photo->isPubliclyVisible()) {
                $this->concealed[$key] = $photo;
            }
        }
    }

    public function sweepAgain(): void
    {
        $photos = $this->concealed;
        $this->concealed = [];

        foreach ($photos as $photo) {
            // Eine andere Anfrage kann es inzwischen wieder eingeblendet haben. Die
            // verschwommene Fassung darf bei jedem oeffentlichen Foto oeffentlich liegen.
            if (!$photo->isPubliclyVisible() && !$this->publicPhotoImages->contains((string) $photo->getImageName(), Photo::BLURRED_FILTER)) {
                $this->apply($photo);
            }
        }

        $this->applyToMovedRides();
        $this->applyToSwitchedCities();
    }

    private function applyToMovedRides(): void
    {
        $rides = $this->movedRides;
        $this->movedRides = [];

        foreach ($rides as $ride) {
            try {
                $this->closedPlaceImages->sync(Ride::class, (string) $ride->getImageName());
            } catch (\Throwable $exception) {
                $this->logger->error('Ride image could not be updated after a change of city', [
                    'ride' => $ride->getId(),
                    'exception' => $exception,
                ]);
            }
        }
    }

    /**
     * Mit einer Stadt werden alle ihre Fotos, ihr Titelbild und die Bilder ihrer
     * Touren oeffentlich oder nicht oeffentlich.
     * Das koennen Tausende sein, deshalb erst nach dem Senden der Antwort. Wird
     * die Stadt per SQL umgeschaltet, raeumt criticalmass:photos:conceal-renditions auf.
     */
    private function applyToSwitchedCities(): void
    {
        $cities = $this->switchedCities;
        $this->switchedCities = [];

        foreach ($cities as $city) {
            try {
                $this->closedPlaceImages->syncAll($city);
            } catch (\Throwable $exception) {
                $this->logger->error('City and ride images could not be updated after switching a city', [
                    'city' => $city->getId(),
                    'exception' => $exception,
                ]);
            }

            try {
                foreach ($this->photoRepository->iterateReleasedByCity($city) as $photo) {
                    $this->apply($photo);
                }
            } catch (\Throwable $exception) {
                $this->logger->error('Photo renditions could not be updated after switching a city', [
                    'city' => $city->getId(),
                    'exception' => $exception,
                ]);
            }
        }
    }

    private function apply(Photo $photo): void
    {
        try {
            // Beides, denn ein oeffentliches Foto kann vor Gaesten verschwimmen: Dann
            // gehoert nur seine verschwommene Fassung nach public/.
            $this->hiddenPhotoCache->conceal($photo);
            $this->hiddenPhotoCache->reveal($photo);
        } catch (\Throwable $exception) {
            // Das Ausblenden selbst ist gespeichert; die Dateien raeumt
            // criticalmass:photos:conceal-renditions nach.
            $this->logger->error('Photo renditions could not be updated after a visibility change', [
                'photo' => $photo->getId(),
                'exception' => $exception,
            ]);
        }
    }
}
