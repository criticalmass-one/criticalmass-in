<?php declare(strict_types=1);

namespace App\Criticalmass\MassTrackImport\Matching;

/**
 * Beantwortet schnell, ob ein Punkt in der Nähe einer von mehreren Strecken liegt.
 *
 * Die Strecken werden in Zellen etwa von der Größe des Radius einsortiert; gefragt
 * werden nur die neun Zellen um den Punkt. Strecken mit grob reduzierten Punkten
 * (Abstand bis 100 m) werden vorher verdichtet, damit Lücken zwischen zwei
 * Stützpunkten nicht als „weit weg“ gelten.
 */
final class ProximityGrid
{
    /**
     * Längere Lücken zwischen zwei Stützpunkten werden nicht aufgefüllt. Sie sind keine
     * gemeinsam gefahrene Strecke, sondern Aufzeichnungslücken oder GPS-Sprünge — und
     * eine präparierte Strecke mit Sprüngen um die halbe Erde ergäbe sonst Hunderttausende
     * Füllpunkte je Abschnitt, bei jedem Abgleich mit der Tour.
     */
    private const float MAX_FILL_METERS = 5_000.0;

    /** @var array<string, list<array{0: float, 1: float}>> */
    private array $cells = [];

    private readonly float $cellLatitude;

    public function __construct(private readonly float $radiusMeters)
    {
        $this->cellLatitude = $radiusMeters / 111_320.0;
    }

    /**
     * @param list<array{0: float, 1: float}> $route
     */
    public function addRoute(array $route): void
    {
        $previous = null;

        foreach ($route as $point) {
            if (null !== $previous) {
                $distance = TrackRideMatcher::meters($previous[0], $previous[1], $point[0], $point[1]);
                $steps = $distance <= self::MAX_FILL_METERS ? (int) floor($distance / ($this->radiusMeters / 2)) : 0;

                for ($step = 1; $step < $steps; ++$step) {
                    $fraction = $step / $steps;
                    $this->add($previous[0] + ($point[0] - $previous[0]) * $fraction, $previous[1] + ($point[1] - $previous[1]) * $fraction);
                }
            }

            $this->add($point[0], $point[1]);
            $previous = $point;
        }
    }

    public function isNear(float $latitude, float $longitude): bool
    {
        [$row, $column] = $this->cell($latitude, $longitude);

        for ($rowOffset = -1; $rowOffset <= 1; ++$rowOffset) {
            for ($columnOffset = -1; $columnOffset <= 1; ++$columnOffset) {
                foreach ($this->cells[($row + $rowOffset) . ':' . ($column + $columnOffset)] ?? [] as $candidate) {
                    if (TrackRideMatcher::meters($latitude, $longitude, $candidate[0], $candidate[1]) <= $this->radiusMeters) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    public function isEmpty(): bool
    {
        return [] === $this->cells;
    }

    private function add(float $latitude, float $longitude): void
    {
        [$row, $column] = $this->cell($latitude, $longitude);
        $this->cells[$row . ':' . $column][] = [$latitude, $longitude];
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function cell(float $latitude, float $longitude): array
    {
        // Längengrade werden zu den Polen hin schmaler; die Zellbreite wächst entsprechend.
        $cellLongitude = $this->cellLatitude / max(0.1, cos(deg2rad($latitude)));

        return [(int) floor($latitude / $this->cellLatitude), (int) floor($longitude / $cellLongitude)];
    }
}
