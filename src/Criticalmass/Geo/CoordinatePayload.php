<?php declare(strict_types=1);

namespace App\Criticalmass\Geo;

/**
 * Prueft latitude und longitude, bevor sie gesetzt werden.
 *
 * Fuer die Schreibwege ohne Validierung der ganzen Entity (Schaetzungen, Orte,
 * Fotos samt EXIF- und Track-Koordinaten). Alle anderen treffen auf
 * Assert\Range an den Entities. Auch nicht endliche Werte liegen ausserhalb des
 * Bereichs.
 */
final class CoordinatePayload
{
    private const array LIMITS = ['latitude' => 90.0, 'longitude' => 180.0];

    private function __construct()
    {
    }

    /**
     * @param array<mixed> $payload
     *
     * @return array<string, string> Feld => Meldung, leer wenn alles passt
     */
    public static function errors(array $payload): array
    {
        $errors = [];

        foreach (self::LIMITS as $field => $limit) {
            $value = $payload[$field] ?? null;

            if (null !== $value && (!is_numeric($value) || !(abs((float) $value) <= $limit))) {
                $errors[$field] = sprintf('%s must be a number between -%d and %d.', $field, $limit, $limit);
            }
        }

        return $errors;
    }
}
