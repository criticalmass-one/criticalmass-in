<?php declare(strict_types=1);

namespace App\Repository;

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

    public function findOneByPlainToken(string $plainToken): ?ApiToken
    {
        return $this->findOneBy(['tokenHash' => ApiToken::hash($plainToken)]);
    }

    /** @return list<ApiToken> */
    public function findForUser(User $user): array
    {
        return $this->findBy(['user' => $user], ['createdAt' => 'DESC', 'id' => 'DESC']);
    }

    /**
     * Offene Antraege zuerst, dann die neuesten.
     *
     * @return list<ApiToken>
     */
    public function findForAdministration(): array
    {
        return $this->createQueryBuilder('t')
            ->addSelect('u')
            ->addSelect('CASE WHEN t.decidedAt IS NULL AND t.revokedAt IS NULL THEN 0 WHEN t.revokedAt IS NULL THEN 1 ELSE 2 END AS HIDDEN sortGroup')
            ->join('t.user', 'u')
            ->orderBy('sortGroup', 'ASC')
            ->addOrderBy('t.createdAt', 'DESC')
            ->addOrderBy('t.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Zaehlt auch frisch widerrufene Tokens mit, sonst liesse sich die Grenze
     * durch Anlegen und Widerrufen umgehen (jeder Antrag loest Mails aus).
     */
    public function countTowardsLimit(User $user): int
    {
        return (int) $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->where('t.user = :user')
            ->andWhere('t.revokedAt IS NULL OR t.createdAt > :yesterday')
            ->setParameter('user', $user)
            ->setParameter('yesterday', new \DateTimeImmutable('-1 day'))
            ->getQuery()
            ->getSingleScalarResult();
    }
}
