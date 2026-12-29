<?php declare(strict_types=1);

namespace App\Criticalmass\DataQuery\Query;

use App\Entity\Photo;
use App\Entity\Ride;
use Doctrine\ORM\QueryBuilder;
use MalteHuebner\DataQueryBundle\Query\AbstractQuery;
use MalteHuebner\DataQueryBundle\Query\OrmQueryInterface;

/**
 * Nimmt Fotos aus Touren mit eingeschraenktem Fotozugriff schon in der
 * Abfrage heraus (F27).
 *
 * Die Abfrage hat keinen Request-Parameter und ist deshalb immer gueltig:
 * DataQuery haengt sie an jede Abfrage, sie wirkt aber nur auf Photo.
 * `enabled`/`deleted` filtert DataQuery selbst ueber DefaultBooleanValue.
 * Ein Nachfilter im Controller verkuerzte die Seiten (`size`) und liess beim
 * Blaettern oeffentliche Fotos aus.
 */
class PublicPhotoQuery extends AbstractQuery implements OrmQueryInterface
{
    public function createOrmQuery(QueryBuilder $queryBuilder): QueryBuilder
    {
        if (Photo::class !== $this->entityFqcn) {
            return $queryBuilder;
        }

        $alias = $queryBuilder->getRootAliases()[0];

        $queryBuilder->andWhere(sprintf(
            'NOT EXISTS (SELECT public_photo_ride.id FROM %s public_photo_ride WHERE public_photo_ride.id = IDENTITY(%s.ride) AND public_photo_ride.restrictedPhotoAccess = true)',
            Ride::class,
            $alias,
        ));

        return $queryBuilder;
    }
}
