<?php declare(strict_types=1);

namespace App\Repository;

use App\Entity\ApiAccessLog;
use App\Entity\ApiToken;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ApiAccessLog>
 */
class ApiAccessLogRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ApiAccessLog::class);
    }

    public function findForTokenQuery(ApiToken $apiToken): Query
    {
        return $this->createQueryBuilder('l')
            ->where('l.apiToken = :token')
            ->setParameter('token', $apiToken)
            ->orderBy('l.createdAt', 'DESC')
            ->addOrderBy('l.id', 'DESC')
            ->getQuery();
    }
}
