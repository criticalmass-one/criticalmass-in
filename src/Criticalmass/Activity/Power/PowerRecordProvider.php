<?php declare(strict_types=1);

namespace App\Criticalmass\Activity\Power;

use App\Entity\User;
use App\Enum\ActivitySport;
use App\Repository\ActivityRepository;

/**
 * Bestleistungen eines Nutzers je Dauer, aus den Kurven seiner Aktivitäten.
 */
class PowerRecordProvider
{
    public function __construct(
        private readonly ActivityRepository $repository,
    ) {
    }

    /**
     * @return list<PowerRecord> kürzeste Dauer zuerst; bei Gleichstand zählt die frühere Aktivität
     */
    public function records(User $user, ?ActivitySport $sport = null, ?int $year = null): array
    {
        $records = [];

        foreach ($this->repository->findPowerCurves($user, $sport, $year) as $row) {
            foreach ($row['powerCurve'] as $seconds => $watts) {
                if (isset($records[$seconds]) && $records[$seconds]->watts >= $watts) {
                    continue;
                }

                $title = trim((string) $row['title']);
                $records[$seconds] = new PowerRecord(
                    $seconds,
                    $watts,
                    $row['id'],
                    '' !== $title ? $title : $row['sport']->label(),
                    $row['startedAt'],
                    $row['timezone'],
                );
            }
        }

        ksort($records);

        return array_values($records);
    }
}
