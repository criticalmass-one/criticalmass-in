<?php declare(strict_types=1);

namespace App\Repository;

use App\Entity\PlannedRoute;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PlannedRoute>
 */
class PlannedRouteRepository extends ServiceEntityRepository
{
    /** So viele Routen darf ein Konto behalten. */
    public const int MAX_PER_ACCOUNT = 2_000;

    public const string MESSAGE_FULL = 'Du hast schon sehr viele Routen gespeichert. Lösche eine alte, bevor du eine neue anlegst.';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PlannedRoute::class);
    }

    /**
     * Zuletzt geänderte zuerst; der Paginator hängt Seite und Anzahl an.
     */
    public function createListQueryBuilder(User $user): QueryBuilder
    {
        return $this->createQueryBuilder('r')
            ->where('r.user = :user')
            ->setParameter('user', $user)
            ->orderBy('r.updatedAt', 'DESC')
            ->addOrderBy('r.id', 'DESC');
    }

    /**
     * Die zuletzt geänderte Route des Kontos, die einen Verlauf hat.
     */
    public function findLatestWithCourse(User $user): ?PlannedRoute
    {
        return $this->createListQueryBuilder($user)
            ->andWhere("r.polyline <> ''")
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function isFull(User $user): bool
    {
        return $this->count(['user' => $user]) >= self::MAX_PER_ACCOUNT;
    }
}
