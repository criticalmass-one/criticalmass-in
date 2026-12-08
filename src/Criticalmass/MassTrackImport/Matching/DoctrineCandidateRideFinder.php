<?php declare(strict_types=1);

namespace App\Criticalmass\MassTrackImport\Matching;

use App\Entity\Ride;
use Doctrine\ORM\EntityManagerInterface;

class DoctrineCandidateRideFinder implements CandidateRideFinderInterface
{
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
            ->orderBy('r.dateTime', 'ASC')
            ->setParameter('from', \DateTime::createFromInterface($from))
            ->setParameter('until', \DateTime::createFromInterface($until))
            ->getQuery()
            ->getResult();

        return $rides;
    }
}
