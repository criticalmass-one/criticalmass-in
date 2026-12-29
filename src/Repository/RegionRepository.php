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
     */
    public function findOneBySlugWithParents(string $slug): ?Region
    {
        return $this->createQueryBuilder('r')
            ->addSelect('p1', 'p2', 'p3')
            ->leftJoin('r.parent', 'p1')
            ->leftJoin('p1.parent', 'p2')
            ->leftJoin('p2.parent', 'p3')
            ->where('r.slug = :slug')
            ->setParameter('slug', $slug)
            ->orderBy('r.id', 'ASC')
            ->setMaxResults(1)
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

