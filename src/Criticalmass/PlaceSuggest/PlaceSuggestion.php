<?php declare(strict_types=1);

namespace App\Criticalmass\PlaceSuggest;

/**
 * Ein Vorschlag der Ortssuche: Name, eine Zeile zur Einordnung, der Ort und, wo bekannt,
 * seine Ausdehnung als `[Süd, Nord, West, Ost]` — die Reihenfolge von Nominatims
 * `boundingbox`, die die Karten hier schon lesen.
 */
final readonly class PlaceSuggestion
{
    /**
     * @param array{float, float, float, float}|null $bounds
     */
    public function __construct(
        public string $label,
        public string $detail,
        public float $latitude,
        public float $longitude,
        public ?array $bounds = null,
    ) {
    }

    /**
     * Ob ein Punkt ein Ort auf der Erde ist. 0/0 ist nie ein Ort, sondern ein fehlender Wert.
     */
    public static function isPlace(float $latitude, float $longitude): bool
    {
        return is_finite($latitude) && is_finite($longitude)
            && abs($latitude) <= 90.0 && abs($longitude) <= 180.0
            && !(abs($latitude) < 1e-6 && abs($longitude) < 1e-6);
    }

    /**
     * @return array{label: string, detail: string, lat: float, lon: float, bounds?: array{float, float, float, float}}
     */
    public function toArray(): array
    {
        $data = ['label' => $this->label, 'detail' => $this->detail, 'lat' => $this->latitude, 'lon' => $this->longitude];

        if (null !== $this->bounds) {
            $data['bounds'] = $this->bounds;
        }

        return $data;
    }

    /**
     * Liest, was `toArray()` schrieb; null, wenn es das nicht ist (ein Eintrag im
     * Zwischenspeicher aus einer anderen Fassung).
     */
    public static function fromArray(mixed $data): ?self
    {
        if (!is_array($data) || !is_string($data['label'] ?? null) || !is_string($data['detail'] ?? null)
            || !is_float($data['lat'] ?? null) || !is_float($data['lon'] ?? null)) {
            return null;
        }

        $bounds = $data['bounds'] ?? null;

        if (null !== $bounds && (!is_array($bounds) || 4 !== count($bounds) || $bounds !== array_filter($bounds, is_float(...)) || !array_is_list($bounds))) {
            return null;
        }

        return new self($data['label'], $data['detail'], $data['lat'], $data['lon'], $bounds);
    }
}
