<?php declare(strict_types=1);

namespace App\Repository;

use App\Entity\FrontpageTeaser;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class FrontpageTeaserRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, FrontpageTeaser::class);
    }

    public function findForFrontpage(): array
    {
        $dateTime = new \DateTime();
        $builder = $this->createQueryBuilder('ft');

        $builder
            // Knoepfe gleich mitladen, das Karussell liest sie sonst je Teaser einzeln
            ->leftJoin('ft.buttons', 'b')
            ->addSelect('b')
            ->orderBy('ft.position')
            ->addOrderBy('b.position', 'ASC')
            ->andWhere(
                $builder->expr()->orX(
                    $builder->expr()->andX(
                        $builder->expr()->lte('ft.validFrom', ':dateTime'),
                        $builder->expr()->gte('ft.validUntil', ':dateTime')
                    ),
                    $builder->expr()->andX(
                        $builder->expr()->isNull('ft.validFrom'),
                        $builder->expr()->isNull('ft.validUntil')
                    )
                )
            )
            ->setParameter('dateTime', $dateTime);

        $query = $builder->getQuery();

        return $query->getResult();
    }
}

