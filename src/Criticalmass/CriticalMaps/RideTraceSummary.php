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
     *
     * @throws \InvalidArgumentException|\DateMalformedStringException wenn Tour oder Startzeit fehlen
     */
    public static function fromArray(array $data): self
    {
        if (!is_numeric($data['rideId'] ?? null) || !is_string($data['rideStart'] ?? null) || '' === trim($data['rideStart'])) {
            throw new \InvalidArgumentException('Incomplete Critical Maps ride.');
        }

        $route = is_array($data['route'] ?? null) ? $data['route'] : null;

        return new self(
            (int) $data['rideId'],
            new \DateTimeImmutable($data['rideStart']),
            (bool) ($data['confirmed'] ?? false),
            is_numeric($data['deviceCount'] ?? null) ? (int) $data['deviceCount'] : 0,
            is_string($route['polyline'] ?? null) ? $route['polyline'] : null,
            is_numeric($route['lengthMeters'] ?? null) ? (int) $route['lengthMeters'] : null,
        );
    }
}
