<?php declare(strict_types=1);

namespace App\Repository;

use App\Criticalmass\Mail\EmailNormalizer;
use App\Entity\Post;
use App\Entity\PostReport;
use App\Entity\User;
use App\Enum\PostReportReasonEnum;
use App\Enum\PostReportStatusEnum;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PostReport>
 */
class PostReportRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PostReport::class);
    }

    /**
     * Offene Meldungen, nach Beitrag gebuendelt, aelteste Meldung zuerst.
     *
     * @return array<int, array{post: Post, reports: list<PostReport>}>
     */
    public function findOpenGroupedByPost(): array
    {
        /** @var list<PostReport> $reports */
        $reports = $this->createQueryBuilder('r')
            ->join('r.post', 'p')
            ->addSelect('p')
            ->where('r.status = :open')
            ->setParameter('open', PostReportStatusEnum::OPEN)
            ->orderBy('r.createdAt', 'ASC')
            ->addOrderBy('r.id', 'ASC')
            ->getQuery()
            ->getResult();

        $grouped = [];

        foreach ($reports as $report) {
            $postId = (int) $report->getPost()->getId();
            $grouped[$postId] ??= ['post' => $report->getPost(), 'reports' => []];
            $grouped[$postId]['reports'][] = $report;
        }

        return $grouped;
    }

    /**
     * @return list<PostReport>
     */
    public function findOpenForPost(Post $post): array
    {
        return $this->findBy(['post' => $post, 'status' => PostReportStatusEnum::OPEN], ['createdAt' => 'ASC']);
    }

    public function hasOpenReportBy(Post $post, User $reporter): bool
    {
        return null !== $this->findOneBy([
            'post' => $post,
            'reporter' => $reporter,
            'status' => PostReportStatusEnum::OPEN,
        ]);
    }

    public function hasOpenReportWithReason(Post $post, PostReportReasonEnum $reason): bool
    {
        return null !== $this->findOneBy(['post' => $post, 'reason' => $reason, 'status' => PostReportStatusEnum::OPEN]);
    }

    /**
     * Offene Meldung eines Gastes zu diesem Beitrag aus diesem Grund. Verglichen wird das
     * Postfach (EmailNormalizer::limiterKey()), nicht die Schreibweise der Adresse.
     */
    public function hasOpenGuestReportByEmail(Post $post, string $email, PostReportReasonEnum $reason): bool
    {
        /** @var list<string> $emails */
        $emails = $this->createQueryBuilder('r')
            ->select('r.reporterEmail')
            ->where('r.post = :post')
            ->andWhere('r.reporter IS NULL')
            ->andWhere('r.reporterEmail IS NOT NULL')
            ->andWhere('r.reason = :reason')
            ->andWhere('r.status = :status')
            ->setParameter('post', $post)
            ->setParameter('reason', $reason)
            ->setParameter('status', PostReportStatusEnum::OPEN)
            ->getQuery()
            ->getSingleColumnResult();

        return \in_array(EmailNormalizer::limiterKey($email), array_map(EmailNormalizer::limiterKey(...), $emails), true);
    }

    /**
     * Meldungen, ueber die vor dem Zeitpunkt entschieden wurde und an denen noch
     * die Adresse eines Gastes steht.
     */
    public function countReporterEmailsDecidedBefore(\DateTime $decidedBefore): int
    {
        return (int) $this->whereReporterEmailDecidedBefore(
            $this->createQueryBuilder('r')->select('COUNT(r.id)'),
            $decidedBefore
        )->getQuery()->getSingleScalarResult();
    }

    /**
     * Leert diese Adressen; die Meldungen selbst bleiben unveraendert.
     *
     * @return int Zahl der geleerten Adressen
     */
    public function clearReporterEmailsDecidedBefore(\DateTime $decidedBefore): int
    {
        return (int) $this->whereReporterEmailDecidedBefore(
            $this->getEntityManager()->createQueryBuilder()
                ->update(PostReport::class, 'r')
                ->set('r.reporterEmail', 'NULL'),
            $decidedBefore
        )->getQuery()->execute();
    }

    private function whereReporterEmailDecidedBefore(QueryBuilder $builder, \DateTime $decidedBefore): QueryBuilder
    {
        return $builder
            ->where('r.status <> :open')
            ->andWhere('r.reporterEmail IS NOT NULL')
            ->andWhere('r.decidedAt < :decidedBefore')
            ->setParameter('open', PostReportStatusEnum::OPEN)
            ->setParameter('decidedBefore', $decidedBefore);
    }

    public function countOpen(): int
    {
        return $this->count(['status' => PostReportStatusEnum::OPEN]);
    }
}
