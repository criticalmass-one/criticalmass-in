<?php declare(strict_types=1);

namespace App\EventListener;

use App\Criticalmass\RouteOverlay\CityRouteOverlayProvider;
use App\Entity\City;
use App\Entity\Ride;
use App\Entity\Track;
use App\Entity\TrackPolyline;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\UnitOfWork;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

/**
 * Leert das zwischengespeicherte Routen-Overlay einer Stadt, sobald sich ein
 * Track, seine Polylinie oder eine Tour der Stadt aendert (Einwand zu #1674).
 *
 * Ohne das stand ein Track, den sein Eigentuemer geloescht oder die Moderation
 * deaktiviert hat, bis zu einer Stunde weiter in der anonymen Overlay-JSON —
 * samt grober Polylinie, also womoeglich mit An- und Heimweg. Wie beim
 * PhotoVisibilityListener an Doctrine gehaengt, damit jeder Weg (Seite, API,
 * MCP, Konsole) erfasst ist.
 *
 * Laeuft der Flush in einer groesseren Transaktion, sehen andere Anfragen bis
 * zum COMMIT noch den alten Stand und legen ihn womoeglich gleich wieder ab.
 * Deshalb leert ein zweiter Durchgang nach dem Senden der Antwort.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
#[AsEventListener(event: KernelEvents::TERMINATE, method: 'invalidateAgain')]
#[AsEventListener(event: ConsoleEvents::TERMINATE, method: 'invalidateAgain')]
class RouteOverlayCacheInvalidator
{
    private const array RIDE_FIELDS = ['enabled', 'dateTime', 'title', 'city', 'slug'];

    /** @var array<int, true> */
    private array $cityIds = [];

    /** @var array<int, true> vor dem COMMIT geleert */
    private array $uncommitted = [];

    public function __construct(
        #[Autowire(service: 'cache.route_overlay')]
        private readonly TagAwareCacheInterface $cache,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $unitOfWork = $args->getObjectManager()->getUnitOfWork();

        foreach ([
            ...$unitOfWork->getScheduledEntityInsertions(),
            ...$unitOfWork->getScheduledEntityUpdates(),
            ...$unitOfWork->getScheduledEntityDeletions(),
        ] as $entity) {
            match (true) {
                $entity instanceof Track => $this->collectTrack($entity, $unitOfWork),
                $entity instanceof TrackPolyline => $this->collectTrack($entity->getTrack(), $unitOfWork),
                $entity instanceof Ride => $this->collectChangedRide($entity, $unitOfWork),
                default => null,
            };
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        if ([] === $this->cityIds) {
            return;
        }

        $cityIds = $this->cityIds;
        $this->cityIds = [];

        if ($args->getObjectManager()->getConnection()->isTransactionActive()) {
            $this->uncommitted += $cityIds;
        }

        $this->invalidate($cityIds);
    }

    public function invalidateAgain(): void
    {
        $cityIds = $this->uncommitted;
        $this->uncommitted = [];

        if ([] !== $cityIds) {
            $this->invalidate($cityIds);
        }
    }

    /**
     * @param array<int, true> $cityIds
     */
    private function invalidate(array $cityIds): void
    {
        foreach (array_keys($cityIds) as $cityId) {
            $this->cache->delete(CityRouteOverlayProvider::versionKey($cityId));
        }

        $this->cache->invalidateTags(array_map(static fn (int $id): string => CityRouteOverlayProvider::cacheTag($id), array_keys($cityIds)));
    }

    private function collectTrack(?Track $track, UnitOfWork $unitOfWork): void
    {
        if (null === $track) {
            return;
        }

        $this->collectRide($track->getRide(), null);

        // Einer anderen Tour zugeordnet: auch die alte Stadt neu aufbauen.
        $previous = $unitOfWork->getEntityChangeSet($track)['ride'][0] ?? null;

        if ($previous instanceof Ride) {
            $this->collectRide($previous, null);
        }
    }

    /**
     * Touren werden oft geschrieben (Teilnahme, Wetter, Schaetzungen); das
     * Overlay haengt nur an wenigen Feldern.
     */
    private function collectChangedRide(Ride $ride, UnitOfWork $unitOfWork): void
    {
        $changed = array_keys($unitOfWork->getEntityChangeSet($ride));

        if ($unitOfWork->isScheduledForUpdate($ride) && [] === array_intersect(self::RIDE_FIELDS, $changed)) {
            return;
        }

        $this->collectRide($ride, $unitOfWork);
    }

    private function collectRide(?Ride $ride, ?UnitOfWork $unitOfWork): void
    {
        $this->collectCity($ride?->getCity());

        if (null !== $ride && null !== $unitOfWork) {
            $previous = $unitOfWork->getEntityChangeSet($ride)['city'][0] ?? null;
            $this->collectCity($previous instanceof City ? $previous : null);
        }
    }

    private function collectCity(?City $city): void
    {
        if (null !== $city?->getId()) {
            $this->cityIds[$city->getId()] = true;
        }
    }
}
