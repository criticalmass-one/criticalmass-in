<?php declare(strict_types=1);

namespace App\Criticalmass\MassTrackImport\Matching;

use App\Entity\Ride;

interface ReferenceRouteProviderInterface
{
    /**
     * Strecken anderer Teilnehmer derselben Tour als Liste von [lat, lon]-Paaren.
     *
     * @param list<int> $excludeTrackIds Tracks, die nicht als Vergleich dienen sollen (etwa der eigene)
     *
     * @return list<list<array{0: float, 1: float}>>
     */
    public function routesForRide(Ride $ride, array $excludeTrackIds = []): array;
}
