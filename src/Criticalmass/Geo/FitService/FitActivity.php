<?php declare(strict_types=1);

namespace App\Criticalmass\Geo\FitService;

/**
 * Was FitReader aus einer FIT-Datei liest.
 */
final readonly class FitActivity
{
    public function __construct(
        /**
         * Je Record-Feld („position_lat“, „altitude“, „heart_rate“ …) die Werte, geschlüsselt
         * nach Unix-Zeitstempel, in der Reihenfolge der Datei. Lage in Grad, Höhe in Metern,
         * Tempo in m/s.
         *
         * @var array<string, array<int, float|int>>
         */
        public array $records,
        /** Sportart der ersten Session, etwa „Cycling“ */
        public ?string $sport,
    ) {
    }
}
