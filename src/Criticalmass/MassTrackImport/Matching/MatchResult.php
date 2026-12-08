<?php declare(strict_types=1);

namespace App\Criticalmass\MassTrackImport\Matching;

/**
 * Ergebnis der Zuordnung eines Tracks.
 *
 * - MATCHED: genau eine Tour passt eindeutig.
 * - REVIEW: Touren in der Nähe, aber keine eindeutig; `matches` enthält die Vorschläge, beste zuerst.
 * - NO_RIDE_NEARBY: im Zeitraum keine Tour im Umkreis — die Datei braucht niemand zu prüfen.
 * - NOT_CYCLING: Die Datei nennt eine andere Sportart.
 */
final readonly class MatchResult
{
    public const string MATCHED = 'matched';
    public const string REVIEW = 'review';
    public const string NO_RIDE_NEARBY = 'no_ride_nearby';
    public const string NOT_CYCLING = 'not_cycling';

    /**
     * @param list<RideMatch> $matches
     */
    public function __construct(
        public string $status,
        public array $matches = [],
    ) {
    }

    public function best(): ?RideMatch
    {
        return $this->matches[0] ?? null;
    }

    public function isMatched(): bool
    {
        return self::MATCHED === $this->status;
    }

    public function isDiscarded(): bool
    {
        return self::NO_RIDE_NEARBY === $this->status || self::NOT_CYCLING === $this->status;
    }
}
