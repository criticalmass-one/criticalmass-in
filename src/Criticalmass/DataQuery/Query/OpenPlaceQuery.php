<?php declare(strict_types=1);

namespace App\Criticalmass\DataQuery\Query;

use App\Criticalmass\Visibility\ContentPlace;
use App\Entity\Photo;
use App\Entity\Post;
use App\Entity\Ride;
use App\Entity\Track;
use Doctrine\ORM\QueryBuilder;
use MalteHuebner\DataQueryBundle\Attribute\QueryAttribute as DataQuery;
use MalteHuebner\DataQueryBundle\Query\AbstractQuery;
use MalteHuebner\DataQueryBundle\Query\OrmQueryInterface;

/**
 * Laesst Touren, Fotos, Beitraege und Tracks abgeschalteter Staedte und Foren
 * (ContentPlace) schon in der Abfrage weg, damit `size` stimmt. Ohne Bedingung
 * an die Eigenschaften gilt sie wie PublicPhotoQuery immer. Der Parameter hebt
 * sie auf, wenn der Aufrufer die genannte Stadt sehen darf.
 * ListParameterConverter setzt ihn zurueck, von aussen wirkt er nicht.
 */
class OpenPlaceQuery extends AbstractQuery implements OrmQueryInterface
{
    public const string PARAMETER = 'includeDisabledCities';

    private const array ENTITIES = [Ride::class, Photo::class, Post::class, Track::class];

    private bool $includeDisabledCities = false;

    #[DataQuery\RequiredQueryParameter(parameterName: self::PARAMETER)]
    public function setIncludeDisabledCities(string $includeDisabledCities): OpenPlaceQuery
    {
        $this->includeDisabledCities = 'true' === $includeDisabledCities;

        return $this;
    }

    public function createOrmQuery(QueryBuilder $queryBuilder): QueryBuilder
    {
        if ($this->includeDisabledCities || !\in_array($this->entityFqcn, self::ENTITIES, true)) {
            return $queryBuilder;
        }

        return $queryBuilder->andWhere(ContentPlace::openCondition($this->entityFqcn, $queryBuilder->getRootAliases()[0]));
    }
}
