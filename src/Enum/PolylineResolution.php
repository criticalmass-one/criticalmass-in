<?php declare(strict_types=1);

namespace App\Enum;

enum PolylineResolution: int
{
    case COARSE = 100;
    case MEDIUM = 10;
    case FINE = 2;

    public function label(): string
    {
        return match ($this) {
            self::COARSE => '100 m',
            self::MEDIUM => '10 m',
            self::FINE => '2 m',
        };
    }

    public function tolerance(): float
    {
        return match ($this) {
            self::COARSE => 0.001,
            self::MEDIUM => 0.0001,
            self::FINE => 0.00002,
        };
    }

    /**
     * Hoechstzahl der Punkte einer gespeicherten Polylinie (Fund G11). Die grobe
     * Fassung geht in Uebersichten mit vielen Strecken und in die Zuordnung neuer
     * Tracks; 2.500 Punkte reichen bei 100 m Abstand fuer 250 km.
     */
    public function maxPoints(): int
    {
        return match ($this) {
            self::COARSE => 2_500,
            self::MEDIUM => 25_000,
            self::FINE => 100_000,
        };
    }
}
