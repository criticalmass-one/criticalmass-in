<?php declare(strict_types=1);

namespace App\Criticalmass\DataQuery\Query;

use App\Entity\Track;
use Doctrine\ORM\QueryBuilder;
use MalteHuebner\DataQueryBundle\Query\AbstractQuery;
use MalteHuebner\DataQueryBundle\Query\OrmQueryInterface;

/**
 * Laedt die Schaetzung eines Tracks gleich mit. Sie ist die inverse Seite
 * eines OneToOne; Doctrine holt sie sonst schon beim Hydrieren je Track mit
 * einer eigenen Abfrage.
 *
 * Ohne Request-Parameter ist die Abfrage immer gueltig, sie wirkt aber nur
 * auf Track.
 */
class TrackEstimateQuery extends AbstractQuery implements OrmQueryInterface
{
    public function createOrmQuery(QueryBuilder $queryBuilder): QueryBuilder
    {
        if (Track::class !== $this->entityFqcn) {
            return $queryBuilder;
        }

        return $queryBuilder
            ->leftJoin($queryBuilder->getRootAliases()[0] . '.rideEstimate', 'track_estimate')
            ->addSelect('track_estimate');
    }
}
