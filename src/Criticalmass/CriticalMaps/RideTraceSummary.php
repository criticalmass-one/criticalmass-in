<?php declare(strict_types=1);

namespace App\Criticalmass\CriticalMaps;

/**
 * Was Critical Maps zu einer geprüften Tour weiß. `deviceCount` zählt
 * App-Geräte in der erkannten Gruppe, nicht Teilnehmer.
 */
final readonly class RideTraceSummary
{
    public function __construct(
        public int $rideId,
        public \DateTimeImmutable $rideStart,
        public bool $confirmed,
        public int $deviceCount,
        public ?string $routePolyline,
        public ?int $routeLengthMeters,
    ) {
    }

    /**
     * @param array<string, mixed> $data ein Eintrag aus `rides` von `/api/city/{slug}/traces`
     */
    public static function fromArray(array $data): self
    {
        $route = is_array($data['route'] ?? null) ? $data['route'] : null;

        return new self(
            (int) $data['rideId'],
            new \DateTimeImmutable((string) $data['rideStart']),
            (bool) ($data['confirmed'] ?? false),
            (int) ($data['deviceCount'] ?? 0),
            isset($route['polyline']) ? (string) $route['polyline'] : null,
            isset($route['lengthMeters']) ? (int) $route['lengthMeters'] : null,
        );
    }
}
