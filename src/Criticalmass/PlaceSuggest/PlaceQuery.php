<?php declare(strict_types=1);

namespace App\Criticalmass\PlaceSuggest;

/**
 * Was der Browser für Ortsvorschläge schickt, geprüft:
 *
 *     {"q": "Lünebu", "lat": 53.25, "lon": 10.41}
 *
 * `lat` und `lon` sind die Mitte der Karte und dürfen beide fehlen. Sie verlassen diesen
 * Server nur auf zwei Nachkommastellen gerundet (rund ein Kilometer): Der Dienst soll
 * Treffer in der Nähe vorziehen, aber nicht erfahren, wo genau jemand hinsieht.
 */
final readonly class PlaceQuery
{
    public const int MIN_LENGTH = 3;
    public const int MAX_LENGTH = 100;

    /** Größer wird eine Anfrage nicht. */
    public const int MAX_BODY_LENGTH = 1024;

    private const int CENTER_DECIMALS = 2;

    private function __construct(
        public string $text,
        public ?float $latitude,
        public ?float $longitude,
    ) {
    }

    /**
     * Liest die Anfrage; null, wenn sie nicht brauchbar ist.
     */
    public static function fromJson(string $json): ?self
    {
        if ('' === $json || strlen($json) > self::MAX_BODY_LENGTH) {
            return null;
        }

        try {
            $data = json_decode($json, true, 3, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (!is_array($data) || array_is_list($data)) {
            return null;
        }

        return self::from($data['q'] ?? null, $data['lat'] ?? null, $data['lon'] ?? null);
    }

    public static function from(mixed $text, mixed $latitude = null, mixed $longitude = null): ?self
    {
        if (!is_string($text) || !mb_check_encoding($text, 'UTF-8')) {
            return null;
        }

        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        $length = mb_strlen($text);

        // Steuerzeichen gehören in keinen Ortsnamen.
        if ($length < self::MIN_LENGTH || $length > self::MAX_LENGTH || 1 === preg_match('/\p{Cc}/u', $text)) {
            return null;
        }

        if (null === $latitude && null === $longitude) {
            return new self($text, null, null);
        }

        if ((!is_int($latitude) && !is_float($latitude)) || (!is_int($longitude) && !is_float($longitude))
            || !PlaceSuggestion::isPlace((float) $latitude, (float) $longitude)) {
            return null;
        }

        return new self($text, round((float) $latitude, self::CENTER_DECIMALS), round((float) $longitude, self::CENTER_DECIMALS));
    }

    /**
     * Unter diesem Wert gilt eine Anfrage als dieselbe: gleicher Text ohne Rücksicht auf
     * Groß- und Kleinschreibung, gleiche gerundete Mitte.
     */
    public function signature(): string
    {
        return mb_strtolower($this->text) . "\n" . (null === $this->latitude ? '' : sprintf('%.2F,%.2F', $this->latitude, $this->longitude));
    }
}
