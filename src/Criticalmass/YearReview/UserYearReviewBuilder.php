<?php declare(strict_types=1);

namespace App\Criticalmass\YearReview;

use App\Entity\Participation;
use App\Entity\Photo;
use App\Entity\Ride;
use App\Entity\Track;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Persönlicher Jahresrückblick: was ein Nutzer in einem Kalenderjahr bei
 * criticalmass.in eingetragen hat. Das Jahr zählt in der Zeitzone der
 * jeweiligen Stadt; gesucht wird mit einem Tag Rand um das UTC-Jahr.
 */
class UserYearReviewBuilder
{
    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    /**
     * @return list<int> Jahre mit Zusage, Track oder Foto, aufsteigend
     */
    public function years(User $user): array
    {
        $years = [];

        foreach ($this->ridesOf($user, null) as $ride) {
            $years[$this->localYear($ride)] = true;
        }

        $years = array_keys($years);
        sort($years);

        return $years;
    }

    public function build(User $user, int $year): ?UserYearReview
    {
        $participations = array_values(array_filter(
            $this->participations($user, $year),
            fn (Participation $participation): bool => $this->localYear($participation->getRide()) === $year,
        ));
        $tracks = array_values(array_filter(
            $this->visible(Track::class, $user, $year),
            fn (Track $track): bool => $this->localYear($track->getRide()) === $year,
        ));
        $photos = array_values(array_filter(
            $this->visible(Photo::class, $user, $year),
            fn (Photo $photo): bool => $this->localYear($photo->getRide()) === $year,
        ));

        if (!$participations && !$tracks && !$photos) {
            return null;
        }

        /** @var array<int, Ride> $rides */
        $rides = [];

        foreach ([...$participations, ...$tracks, ...$photos] as $entry) {
            $ride = $entry->getRide();

            if ($ride) {
                $rides[$ride->getId()] = $ride;
            }
        }

        $rides = array_values($rides);
        usort($rides, static fn (Ride $a, Ride $b): int => $a->getDateTime() <=> $b->getDateTime());

        $ridesPerMonth = array_fill(1, 12, 0);
        $cities = [];

        foreach ($rides as $ride) {
            ++$ridesPerMonth[(int) $this->local($ride)->format('n')];
            $cityName = (string) $ride->getCity()?->getCity();
            $cities[$cityName] = ($cities[$cityName] ?? 0) + 1;
        }

        arsort($cities);

        $kilometers = 0.0;
        $seconds = 0;

        foreach ($tracks as $track) {
            $kilometers += (float) $track->getDistance();

            if ($track->getStartDateTime() && $track->getEndDateTime()) {
                $seconds += max(0, $track->getEndDateTime()->getTimestamp() - $track->getStartDateTime()->getTimestamp());
            }
        }

        $years = $this->years($user);

        return new UserYearReview(
            year: $year,
            rides: $rides,
            confirmedParticipations: count($participations),
            ridesPerMonth: $ridesPerMonth,
            cities: $cities,
            trackCount: count($tracks),
            trackKilometers: round($kilometers, 1),
            trackHours: round($seconds / 3600, 1),
            photoCount: count($photos),
            years: $years,
        );
    }

    /**
     * Gefahrene oder zugesagte Touren des Nutzers; ohne Jahr alle.
     *
     * @return list<Ride>
     */
    private function ridesOf(User $user, ?int $year): array
    {
        $rides = [];

        foreach ([...$this->participations($user, $year), ...$this->visible(Track::class, $user, $year), ...$this->visible(Photo::class, $user, $year)] as $entry) {
            $rides[$entry->getRide()->getId()] = $entry->getRide();
        }

        return array_values($rides);
    }

    /**
     * @return list<Participation>
     */
    private function participations(User $user, ?int $year): array
    {
        $builder = $this->entityManager->createQueryBuilder()
            ->select('p', 'r', 'c')
            ->from(Participation::class, 'p')
            ->join('p.ride', 'r')
            ->join('r.city', 'c')
            ->where('p.user = :user')
            ->andWhere('p.goingYes = true')
            ->andWhere('p.duplicate = false')
            ->andWhere('r.enabled = true')
            ->setParameter('user', $user);

        $this->limitToYear($builder, $year);

        return $builder->getQuery()->getResult();
    }

    /**
     * @template T of Track|Photo
     *
     * @param class-string<T> $entityClass
     *
     * @return list<T>
     */
    private function visible(string $entityClass, User $user, ?int $year): array
    {
        $builder = $this->entityManager->createQueryBuilder()
            ->select('e', 'r', 'c')
            ->from($entityClass, 'e')
            ->join('e.ride', 'r')
            ->join('r.city', 'c')
            ->where('e.user = :user')
            ->andWhere('e.enabled = true')
            ->andWhere('e.deleted = false')
            ->andWhere('r.enabled = true')
            ->setParameter('user', $user);

        $this->limitToYear($builder, $year);

        return $builder->getQuery()->getResult();
    }

    private function limitToYear(\Doctrine\ORM\QueryBuilder $builder, ?int $year): void
    {
        if (null === $year) {
            $builder->andWhere('r.dateTime IS NOT NULL');

            return;
        }

        $utc = new \DateTimeZone('UTC');

        $builder
            ->andWhere('r.dateTime >= :start')
            ->andWhere('r.dateTime < :end')
            ->setParameter('start', new \DateTime(sprintf('%d-12-31 00:00:00', $year - 1), $utc))
            ->setParameter('end', new \DateTime(sprintf('%d-01-02 00:00:00', $year + 1), $utc));
    }

    private function local(Ride $ride): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($ride->getDateTime())
            ->setTimezone(new \DateTimeZone($ride->getCity()?->getTimezone() ?: 'Europe/Berlin'));
    }

    private function localYear(?Ride $ride): ?int
    {
        return $ride ? (int) $this->local($ride)->format('Y') : null;
    }
}
