<?php declare(strict_types=1);

namespace App\Criticalmass\DataQuery\Query;

use App\Entity\City;
use App\Entity\Ride;
use Doctrine\ORM\QueryBuilder;
use MalteHuebner\DataQueryBundle\Attribute\QueryAttribute as DataQuery;
use MalteHuebner\DataQueryBundle\Query\AbstractQuery;
use MalteHuebner\DataQueryBundle\Query\OrmQueryInterface;

/**
 * Laesst Touren abgeschalteter Staedte schon in der Abfrage weg, damit `size`
 * stimmt. Ohne Bedingung an die Eigenschaften gilt sie wie PublicPhotoQuery
 * immer. Der Parameter hebt sie auf, wenn der Aufrufer die Stadt sehen darf.
 * ListParameterConverter setzt ihn zurueck, von aussen wirkt er nicht.
 */
class VisibleCityRideQuery extends AbstractQuery implements OrmQueryInterface
{
    public const string PARAMETER = 'includeDisabledCities';

    private bool $includeDisabledCities = false;

    #[DataQuery\RequiredQueryParameter(parameterName: self::PARAMETER)]
    public function setIncludeDisabledCities(string $includeDisabledCities): VisibleCityRideQuery
    {
        $this->includeDisabledCities = 'true' === $includeDisabledCities;

        return $this;
    }

    public function createOrmQuery(QueryBuilder $queryBuilder): QueryBuilder
    {
        if (Ride::class !== $this->entityFqcn || $this->includeDisabledCities) {
            return $queryBuilder;
        }

        return $queryBuilder->andWhere(sprintf(
            'NOT EXISTS (SELECT disabled_city.id FROM %s disabled_city WHERE disabled_city.id = IDENTITY(%s.city) AND disabled_city.enabled = false)',
            City::class,
            $queryBuilder->getRootAliases()[0],
        ));
    }
}
