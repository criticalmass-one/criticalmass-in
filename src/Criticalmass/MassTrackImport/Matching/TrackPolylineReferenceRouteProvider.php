<?php declare(strict_types=1);

namespace App\Criticalmass\MassTrackImport\Matching;

use App\Criticalmass\Geo\PointReduction\PointCap;
use App\Entity\Ride;
use App\Entity\TrackPolyline;
use App\Enum\PolylineResolution;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Liefert die gekürzten Strecken der anderen Teilnehmer einer Tour aus der groben Polylinie
 * (100 m), die beim Upload ohnehin berechnet wird.
 */
class TrackPolylineReferenceRouteProvider implements ReferenceRouteProviderInterface
{
    /** @var array<int, array<int, list<array{0: float, 1: float}>>> Strecken je Tour, je Track-ID */
    private array $cache = [];

    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public function routesForRide(Ride $ride, array $excludeTrackIds = []): array
    {
        $rideId = (int) $ride->getId();

        if (!array_key_exists($rideId, $this->cache)) {
            $this->cache[$rideId] = $this->load($ride);
        }

        $routes = [];

        foreach ($this->cache[$rideId] as $trackId => $route) {
            if (!in_array($trackId, $excludeTrackIds, true)) {
                $routes[] = $route;
            }
        }

        return $routes;
    }

    /** Für lange Läufe wie die Auswertung: gespeicherte Strecken vergessen. */
    public function reset(): void
    {
        $this->cache = [];
    }

    /**
     * @return array<int, list<array{0: float, 1: float}>>
     */
    private function load(Ride $ride): array
    {
        /** @var list<array{trackId: int, polyline: string}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->from(TrackPolyline::class, 'p')
            ->select('IDENTITY(p.track) AS trackId', 'p.polyline')
            ->join('p.track', 't')
            ->where('t.ride = :ride')
            ->andWhere('t.enabled = true')
            ->andWhere('t.deleted = false')
            ->andWhere('p.resolution = :resolution')
            ->setParameter('ride', $ride)
            ->setParameter('resolution', PolylineResolution::COARSE->value)
            ->getQuery()
            ->getArrayResult();

        $routes = [];

        foreach ($rows as $row) {
            // Aeltere grobe Polylinien sind nicht begrenzt (Fund G11); fuer den Vergleich
            // genuegt dieselbe Hoechstzahl wie fuer neue.
            $pairs = PointCap::cap(\Polyline::pair(\Polyline::decode($row['polyline'])), PolylineResolution::COARSE->maxPoints());
            $route = [];

            foreach ($pairs as $pair) {
                $route[] = [(float) $pair[0], (float) $pair[1]];
            }

            if (count($route) >= 2) {
                $routes[(int) $row['trackId']] = $route;
            }
        }

        return $routes;
    }
}
