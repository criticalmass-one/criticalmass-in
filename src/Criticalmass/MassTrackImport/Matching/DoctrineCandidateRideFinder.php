<?php declare(strict_types=1);

namespace App\Criticalmass\MassTrackImport\Matching;

use App\Criticalmass\Visibility\ContentPlace;
use App\Entity\Ride;
use Doctrine\ORM\EntityManagerInterface;

class DoctrineCandidateRideFinder implements CandidateRideFinderInterface
{
    /**
     * Obergrenze als letzte Sicherung: Der Matcher begrenzt die Spanne eines Tracks auf
     * einen Tag, in dem selbst am letzten Freitag weit weniger Touren beginnen.
     */
    public const int MAX_RESULTS = 2000;

    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public function findStartingBetween(\DateTimeInterface $from, \DateTimeInterface $until): array
    {
        /** @var list<Ride> $rides */
        $rides = $this->entityManager->createQueryBuilder()
            ->select('r', 'c')
            ->from(Ride::class, 'r')
            ->join('r.city', 'c')
            ->where('r.dateTime >= :from')
            ->andWhere('r.dateTime <= :until')
            ->andWhere('r.enabled = true')
            ->andWhere(ContentPlace::openCondition(Ride::class, 'r'))
            ->orderBy('r.dateTime', 'ASC')
            ->setMaxResults(self::MAX_RESULTS)
            ->setParameter('from', \DateTime::createFromInterface($from))
            ->setParameter('until', \DateTime::createFromInterface($until))
            ->getQuery()
            ->getResult();

        return $rides;
    }
}
