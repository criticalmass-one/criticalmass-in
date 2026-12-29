<?php declare(strict_types=1);

namespace App\Criticalmass\UserHeatmap;

use App\Entity\User;
use App\Repository\TrackRepository;

/**
 * Die sichtbaren Tracks eines Nutzers, so knapp wie die Heatmap sie braucht.
 *
 * Als Datum gilt der Tag der Tour in der Zeitzone der Stadt, nicht der Beginn
 * der Aufzeichnung: Der stimmt nicht immer, und im Profil stehen dieselben
 * Tracks ebenfalls unter dem Datum der Tour.
 */
class UserHeatmapProvider
{
    public function __construct(private readonly TrackRepository $trackRepository)
    {
    }

    /** @return list<array{date: string|null, city: string|null, polyline: string}> */
    public function tracks(User $user): array
    {
        return array_map(fn (array $row): array => [
            'date' => $this->localDate($row),
            'city' => $row['city'],
            'polyline' => $row['polyline'],
        ], $this->trackRepository->findHeatmapRows($user, true));
    }

    /** @return array{years: list<int>, cities: list<string>} */
    public function filterChoices(User $user): array
    {
        $years = [];
        $cities = [];

        foreach ($this->trackRepository->findHeatmapRows($user, false) as $row) {
            if (null !== $date = $this->localDate($row)) {
                $years[(int) substr($date, 0, 4)] = true;
            }

            if (null !== $row['city']) {
                $cities[$row['city']] = true;
            }
        }

        $years = array_keys($years);
        rsort($years);

        $cities = array_map(strval(...), array_keys($cities));
        (new \Collator('de_DE'))->sort($cities);

        return ['years' => $years, 'cities' => array_values($cities)];
    }

    /** @param array{rideDateTime: \DateTime|null, startDateTime: \DateTime|null, timezone: string|null, ...} $row */
    private function localDate(array $row): ?string
    {
        $dateTime = $row['rideDateTime'] ?? $row['startDateTime'];

        if (null === $dateTime) {
            return null;
        }

        return (clone $dateTime)->setTimezone(new \DateTimeZone($row['timezone'] ?? 'Europe/Berlin'))->format('Y-m-d');
    }
}
