<?php declare(strict_types=1);

namespace App\Criticalmass\Activity\Calendar;

use App\Entity\Activity;
use App\Entity\User;
use App\Repository\ActivityRepository;

/**
 * Ordnet die Aktivitäten eines Jahres oder Monats ihren Tagen zu.
 *
 * Ein Tag ist der Ortstag der Aktivität (`Activity::timezone`), nicht der UTC-Tag:
 * Eine Fahrt um 00:30 Uhr Ortszeit gehört zum neuen Tag. Deshalb wird mit einem Tag
 * Rand geladen und in PHP sortiert.
 */
class ActivityCalendarBuilder
{
    public function __construct(
        private readonly ActivityRepository $repository,
    ) {
    }

    /**
     * @return array{
     *     year: int,
     *     totals: array{count: int, distance: float, movingSeconds: int},
     *     months: array<int, array{month: int, count: int, distance: float, movingSeconds: int, days: array<int, int>}>,
     *     weeks: list<int>,
     *     maxDaySeconds: int,
     *     maxWeekSeconds: int
     * }
     */
    public function year(User $user, int $year): array
    {
        $months = [];

        for ($month = 1; $month <= 12; ++$month) {
            $days = (int) (new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))->format('t');
            $months[$month] = ['month' => $month, 'count' => 0, 'distance' => 0.0, 'movingSeconds' => 0, 'days' => array_fill(1, $days, 0)];
        }

        $weeks = array_fill(0, 53, 0);
        $totals = ['count' => 0, 'distance' => 0.0, 'movingSeconds' => 0];

        foreach ($this->load($user, new \DateTimeImmutable(sprintf('%04d-01-01', $year)), new \DateTimeImmutable(sprintf('%04d-01-01', $year + 1))) as [$activity, $local]) {
            if ((int) $local->format('Y') !== $year) {
                continue;
            }

            $month = (int) $local->format('n');
            ++$months[$month]['count'];
            $months[$month]['distance'] += $activity->getDistance();
            $months[$month]['movingSeconds'] += $activity->getMovingSeconds();
            $months[$month]['days'][(int) $local->format('j')] += $activity->getMovingSeconds();

            $weeks[min(52, intdiv((int) $local->format('z'), 7))] += $activity->getMovingSeconds();

            ++$totals['count'];
            $totals['distance'] += $activity->getDistance();
            $totals['movingSeconds'] += $activity->getMovingSeconds();
        }

        return [
            'year' => $year,
            'totals' => $totals,
            'months' => $months,
            'weeks' => $weeks,
            'maxDaySeconds' => max(1, ...array_map(static fn (array $month): int => max($month['days']), $months)),
            'maxWeekSeconds' => max(1, ...$weeks),
        ];
    }

    /**
     * @return array{
     *     year: int,
     *     month: int,
     *     totals: array{count: int, distance: float, movingSeconds: int},
     *     weeks: list<list<array{date: \DateTimeImmutable, inMonth: bool, movingSeconds: int, activities: list<Activity>}>>,
     *     maxDaySeconds: int
     * }
     */
    public function month(User $user, int $year, int $month): array
    {
        $first = new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));
        $next = $first->modify('first day of next month');

        /** @var array<string, list<Activity>> $byDay */
        $byDay = [];
        $totals = ['count' => 0, 'distance' => 0.0, 'movingSeconds' => 0];

        foreach ($this->load($user, $first, $next) as [$activity, $local]) {
            if ($local->format('Y-m') !== $first->format('Y-m')) {
                continue;
            }

            $byDay[$local->format('Y-m-d')][] = $activity;
            ++$totals['count'];
            $totals['distance'] += $activity->getDistance();
            $totals['movingSeconds'] += $activity->getMovingSeconds();
        }

        // Montag der ersten bis Sonntag der letzten Woche.
        $day = $first->modify('-' . ((int) $first->format('N') - 1) . ' days');
        $last = $next->modify('-1 day');
        $end = $last->modify('+' . (7 - (int) $last->format('N')) . ' days');

        $weeks = [];
        $maxDaySeconds = 1;

        while ($day <= $end) {
            $week = [];

            for ($i = 0; $i < 7; ++$i) {
                $activities = $byDay[$day->format('Y-m-d')] ?? [];
                $seconds = array_sum(array_map(static fn (Activity $activity): int => $activity->getMovingSeconds(), $activities));
                $maxDaySeconds = max($maxDaySeconds, $seconds);

                $week[] = [
                    'date' => $day,
                    'inMonth' => $day->format('Y-m') === $first->format('Y-m'),
                    'movingSeconds' => $seconds,
                    'activities' => $activities,
                ];

                $day = $day->modify('+1 day');
            }

            $weeks[] = $week;
        }

        return ['year' => $year, 'month' => $month, 'totals' => $totals, 'weeks' => $weeks, 'maxDaySeconds' => $maxDaySeconds];
    }

    /**
     * @return list<array{0: Activity, 1: \DateTimeImmutable}> Aktivität und ihr Beginn in Ortszeit, früheste zuerst
     */
    private function load(User $user, \DateTimeImmutable $from, \DateTimeImmutable $until): array
    {
        $utc = new \DateTimeZone('UTC');
        $rows = [];

        $activities = $this->repository->findBetween(
            $user,
            new \DateTime($from->modify('-1 day')->format('Y-m-d 00:00:00'), $utc),
            new \DateTime($until->modify('+1 day')->format('Y-m-d 00:00:00'), $utc),
        );

        foreach ($activities as $activity) {
            $rows[] = [$activity, \DateTimeImmutable::createFromMutable($activity->getStartedAt())->setTimezone(new \DateTimeZone($activity->getTimezone()))];
        }

        return $rows;
    }
}
