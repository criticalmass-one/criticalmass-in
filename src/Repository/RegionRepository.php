<?php declare(strict_types=1);

namespace App\Repository;

use App\Entity\Region;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

class RegionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Region::class);
    }

    /**
     * Wie findOneBySlug(), laedt aber die Elternkette bis zur Welt mit, die der
     * Brotkrumenpfad und der RegionRouter sonst Stufe fuer Stufe nachladen.
     * Einige Slugs sind doppelt vergeben; ORDER BY r.id trifft dieselbe Region wie
     * bisher findOneBySlug() (dort ohne Sortierung, faktisch die kleinste id).
     *
     * @param string|null $parentSlug Slug der Elternregion aus der Adresse. Er entscheidet zwischen
     *                                gleichnamigen Regionen (Georgia in den USA und in Asien), schliesst
     *                                aber keine aus: Adressen mit falschem Elternteil gelten weiter.
     */
    public function findOneBySlugWithParents(string $slug, ?string $parentSlug = null): ?Region
    {
        $builder = $this->createQueryBuilder('r')
            ->addSelect('p1', 'p2', 'p3')
            ->leftJoin('r.parent', 'p1')
            ->leftJoin('p1.parent', 'p2')
            ->leftJoin('p2.parent', 'p3')
            ->where('r.slug = :slug')
            ->setParameter('slug', $slug)
            ->setMaxResults(1);

        if (null !== $parentSlug) {
            $builder
                ->addSelect('CASE WHEN p1.slug = :parentSlug THEN 0 ELSE 1 END AS HIDDEN parentRank')
                ->setParameter('parentSlug', $parentSlug)
                ->orderBy('parentRank', 'ASC');
        }

        return $builder
            ->addOrderBy('r.id', 'ASC')
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findByParentRegion(Region $region): array
    {
        $builder = $this->createQueryBuilder('r');

        $builder
            ->select('r')
            ->where($builder->expr()->eq('r.parent', ':region'))
            ->setParameter('region', $region)
            ->addOrderBy('r.name', 'ASC');

        $query = $builder->getQuery();

        return $query->getResult();
    }

    /**
     * Die Regionen, in denen Staedte liegen duerfen (NewCityCheck::acceptsCities()).
     *
     * @param Region|null $current Region der bearbeiteten Stadt. Sie bleibt immer waehlbar, sonst
     *                             zoege die Stadt beim Speichern still in die erste Region der Liste um.
     */
    public function createCityRegionQueryBuilder(?Region $current = null): QueryBuilder
    {
        $builder = $this->createQueryBuilder('region')
            ->join('region.parent', 'region2')
            ->leftJoin('region2.parent', 'region3')
            ->where('region3.parent IS NOT NULL')
            ->orWhere(sprintf('NOT EXISTS (SELECT child.id FROM %s child WHERE child.parent = region)', Region::class))
            ->orderBy('region2.name', 'ASC')
            ->addOrderBy('region.name', 'ASC');

        if (null !== $current) {
            $builder
                ->orWhere('region = :current')
                ->setParameter('current', $current);
        }

        return $builder;
    }

    /**
     * Die Region einer neuen Stadt anhand ihrer Adresse: das Bundesland, sonst das Land,
     * wenn es im Verzeichnis keine Unterregionen hat. Null, wenn beides nicht passt.
     *
     * @param list<string> $stateNames   moegliche Namen des Bundeslandes, der erste Treffer gilt
     * @param list<string> $countryNames Namen des Landes; leer, wenn es unbekannt ist
     */
    public function findForAddress(array $stateNames, array $countryNames = []): ?Region
    {
        if ([] !== $stateNames) {
            $builder = $this->createCityRegionQueryBuilder()
                ->andWhere('region.name IN (:stateNames)')
                ->setParameter('stateNames', $stateNames)
                ->addOrderBy('region.id', 'ASC');

            // Einige Namen gibt es mehrfach, etwa Georgia in den USA und in Asien.
            if ([] !== $countryNames) {
                $builder
                    ->andWhere('region2.name IN (:countryNames)')
                    ->setParameter('countryNames', $countryNames);
            }

            /** @var list<Region> $regions */
            $regions = $builder->getQuery()->getResult();

            foreach ($stateNames as $stateName) {
                foreach ($regions as $region) {
                    if ($region->getName() === $stateName) {
                        return $region;
                    }
                }
            }
        }

        if ([] === $countryNames) {
            return null;
        }

        return $this->createCityRegionQueryBuilder()
            ->andWhere('region.name IN (:countryNames)')
            // Ein Land liegt direkt unter einem Kontinent.
            ->andWhere('region3.id IS NOT NULL')
            ->andWhere('region3.parent IS NULL')
            ->setParameter('countryNames', $countryNames)
            ->addOrderBy('region.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function countChildren(Region $region): int
    {
        $builder = $this->createQueryBuilder('r');

        $builder
            ->select('COUNT(r)')
            ->where($builder->expr()->eq('r.parent', ':region'))
            ->setParameter('region', $region);

        $query = $builder->getQuery();

        return (int) $query->getSingleScalarResult();
    }
}

