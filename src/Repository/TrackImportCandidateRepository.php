<?php declare(strict_types=1);

namespace App\Repository;

use App\Entity\TrackImportCandidate;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

class TrackImportCandidateRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TrackImportCandidate::class);
    }

    public function findCandidatesForUser(User $user): array
    {
        $builder = $this->createQueryBuilder('tic');

        $builder
            ->where($builder->expr()->eq('tic.rejected', ':rejected'))
            ->setParameter('rejected', false)
            ->andWhere($builder->expr()->eq('tic.user', ':user'))
            ->setParameter('user', $user)
            ->join('tic.ride', 'r')
            ->orderBy('r.dateTime', 'ASC');

        $query = $builder->getQuery();

        return $query->getResult();
    }

    /**
     * Upload candidates of the user that have been matched to a ride and await confirmation.
     *
     * @return TrackImportCandidate[]
     */
    public function findMatchedUploadCandidatesForUser(User $user): array
    {
        $builder = $this->createQueryBuilder('tic');

        $builder
            ->where($builder->expr()->eq('tic.rejected', ':rejected'))
            ->setParameter('rejected', false)
            ->andWhere($builder->expr()->eq('tic.user', ':user'))
            ->setParameter('user', $user)
            ->andWhere($builder->expr()->eq('tic.source', ':source'))
            ->setParameter('source', TrackImportCandidate::CANDIDATE_SOURCE_UPLOAD)
            ->join('tic.ride', 'r')
            ->orderBy('r.dateTime', 'ASC');

        return $builder->getQuery()->getResult();
    }

    /**
     * Upload candidates of the user that could not be matched to a ride (parked for review).
     *
     * @return TrackImportCandidate[]
     */
    public function findParkedUploadCandidatesForUser(User $user): array
    {
        $builder = $this->createQueryBuilder('tic');

        $builder
            ->where($builder->expr()->eq('tic.rejected', ':rejected'))
            ->setParameter('rejected', false)
            ->andWhere($builder->expr()->eq('tic.user', ':user'))
            ->setParameter('user', $user)
            ->andWhere($builder->expr()->eq('tic.source', ':source'))
            ->setParameter('source', TrackImportCandidate::CANDIDATE_SOURCE_UPLOAD)
            ->andWhere($builder->expr()->isNull('tic.ride'))
            ->orderBy('tic.createdAt', 'DESC');

        return $builder->getQuery()->getResult();
    }

    /**
     * Offene Uploads für die Prüfseite: erst die zugeordneten, dann die ungeklärten, je die
     * neueste Aufzeichnung zuerst.
     */
    public function findReviewableUploadsQuery(User $user): Query
    {
        return $this->reviewableUploads($user)
            ->addSelect('CASE WHEN tic.ride IS NULL THEN 1 ELSE 0 END AS HIDDEN unresolved')
            ->orderBy('unresolved', 'ASC')
            ->addOrderBy('tic.startDateTime', 'DESC')
            ->addOrderBy('tic.id', 'DESC')
            ->getQuery();
    }

    /**
     * @return array{matched: int, unresolved: int}
     */
    public function countReviewableUploads(User $user): array
    {
        /** @var array{matched: int|string, total: int|string} $counts */
        $counts = $this->reviewableUploads($user)
            ->select('COUNT(tic.ride) AS matched', 'COUNT(tic.id) AS total')
            ->getQuery()
            ->getSingleResult();

        return ['matched' => (int) $counts['matched'], 'unresolved' => (int) $counts['total'] - (int) $counts['matched']];
    }

    private function reviewableUploads(User $user): QueryBuilder
    {
        return $this->createQueryBuilder('tic')
            ->where('tic.user = :user')
            ->andWhere('tic.rejected = false')
            ->andWhere('tic.source = :source')
            ->setParameter('user', $user)
            ->setParameter('source', TrackImportCandidate::CANDIDATE_SOURCE_UPLOAD);
    }

    /**
     * Upload candidates that are rejected or older than the given threshold and were never
     * confirmed (confirmed candidates are removed on import). Strava candidates are excluded.
     *
     * @return TrackImportCandidate[]
     */
    public function findPurgeableUploadCandidates(\DateTimeInterface $expiredBefore): array
    {
        $builder = $this->createQueryBuilder('tic');

        $builder
            ->where($builder->expr()->eq('tic.source', ':source'))
            ->setParameter('source', TrackImportCandidate::CANDIDATE_SOURCE_UPLOAD)
            ->andWhere($builder->expr()->orX(
                $builder->expr()->eq('tic.rejected', ':rejected'),
                $builder->expr()->lt('tic.createdAt', ':expiredBefore'),
            ))
            ->setParameter('rejected', true)
            ->setParameter('expiredBefore', $expiredBefore)
            ->orderBy('tic.createdAt', 'ASC');

        return $builder->getQuery()->getResult();
    }

    /**
     * All stored upload-candidate file paths still referenced by a candidate row.
     *
     * @return string[]
     */
    public function findReferencedUploadFilenames(): array
    {
        $builder = $this->createQueryBuilder('tic');

        $builder
            ->select('tic.trackFilename')
            ->where($builder->expr()->eq('tic.source', ':source'))
            ->setParameter('source', TrackImportCandidate::CANDIDATE_SOURCE_UPLOAD)
            ->andWhere($builder->expr()->isNotNull('tic.trackFilename'));

        return array_column($builder->getQuery()->getScalarResult(), 'trackFilename');
    }

    public function countStravaCandidates(): int
    {
        return $this->count(['source' => TrackImportCandidate::CANDIDATE_SOURCE_STRAVA]);
    }

    /**
     * @return int number of removed candidates
     */
    public function removeStravaCandidates(): int
    {
        return (int) $this->createQueryBuilder('tic')
            ->delete()
            ->where('tic.source = :source')
            ->setParameter('source', TrackImportCandidate::CANDIDATE_SOURCE_STRAVA)
            ->getQuery()
            ->execute();
    }

    /**
     * Zeigt noch eine andere Zeile auf dieselbe Datei? Ältere Dateien liegen nicht je Konto,
     * dort teilen sich zwei Konten mit demselben Upload eine Datei.
     */
    public function isTrackFileShared(TrackImportCandidate $candidate): bool
    {
        if (null === $candidate->getTrackFilename()) {
            return false;
        }

        return 0 < (int) $this->createQueryBuilder('tic')
            ->select('COUNT(tic.id)')
            ->where('tic.trackFilename = :path')
            ->andWhere('tic.id != :id')
            ->setParameter('path', $candidate->getTrackFilename())
            ->setParameter('id', $candidate->getId())
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Wie isTrackFileShared(), aber für einen Kandidaten, dessen Zeile schon gelöscht ist.
     */
    public function isTrackFileReferenced(string $trackFilename): bool
    {
        return 0 < $this->count(['trackFilename' => $trackFilename]);
    }

    /**
     * Sperrt die Zeile bis zum Ende der Transaktion und wartet dafür auf andere Anfragen.
     *
     * @return bool false, wenn es die Zeile nicht (mehr) gibt
     */
    public function lockCandidate(TrackImportCandidate $candidate): bool
    {
        return null !== $this->createQueryBuilder('tic')
            ->select('tic.id')
            ->where('tic.id = :id')
            ->setParameter('id', $candidate->getId())
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult();
    }
}
