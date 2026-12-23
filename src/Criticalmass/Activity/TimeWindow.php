<?php declare(strict_types=1);

namespace App\Criticalmass\Activity;

/**
 * Der Ausschnitt einer Datei, der zur Aktivität gehört. Strava legt einer geteilten oder
 * gekürzten Aktivität im Export die vollständige Originaldatei bei.
 */
final readonly class TimeWindow
{
    /** So weit darf die Datei überstehen, ohne dass geschnitten wird. */
    public const int TOLERANCE_SECONDS = 60;

    /**
     * @param int $start Unix-Zeit
     * @param int $end   Unix-Zeit
     */
    public function __construct(
        public int $start,
        public int $end,
    ) {
    }

    public function contains(int $timestamp): bool
    {
        return $timestamp >= $this->start && $timestamp <= $this->end;
    }

    /**
     * Steht die Aufzeichnung an einem Ende deutlich über?
     */
    public function cuts(int $firstTimestamp, int $lastTimestamp): bool
    {
        return $firstTimestamp < $this->start - self::TOLERANCE_SECONDS || $lastTimestamp > $this->end + self::TOLERANCE_SECONDS;
    }
}
