<?php declare(strict_types=1);

namespace App\Repository;

use Doctrine\ORM\Query;
use App\Entity\ApiToken;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ApiToken>
 */
class ApiTokenRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ApiToken::class);
    }

    public function findOneByPlainToken(#[\SensitiveParameter] string $plainToken): ?ApiToken
    {
        return $this->findOneBy(['tokenHash' => ApiToken::hash($plainToken)]);
    }

    public function findForUserQuery(User $user): Query
    {
        return $this->createQueryBuilder('t')
            ->where('t.user = :user')
            ->setParameter('user', $user)
            ->orderBy('t.createdAt', 'DESC')
            ->addOrderBy('t.id', 'DESC')
            ->getQuery();
    }

    /**
     * Offene Antraege zuerst, dann die neuesten.
     */
    public function findForAdministrationQuery(): Query
    {
        return $this->createQueryBuilder('t')
            ->addSelect('u')
            ->addSelect('CASE WHEN t.decidedAt IS NULL AND t.revokedAt IS NULL THEN 0 WHEN t.revokedAt IS NULL THEN 1 ELSE 2 END AS HIDDEN sortGroup')
            ->join('t.user', 'u')
            ->orderBy('sortGroup', 'ASC')
            ->addOrderBy('t.createdAt', 'DESC')
            ->addOrderBy('t.id', 'DESC')
            ->getQuery();
    }

    public function countRecentRequests(User $user): int
    {
        return (int) $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->where('t.user = :user')
            ->andWhere('t.createdAt > :yesterday')
            ->setParameter('user', $user)
            ->setParameter('yesterday', new \DateTimeImmutable('-1 day'))
            ->getQuery()
            ->getSingleScalarResult();
    }
}
