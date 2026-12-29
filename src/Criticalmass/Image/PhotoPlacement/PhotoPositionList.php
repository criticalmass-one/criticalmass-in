<?php declare(strict_types=1);

namespace App\Criticalmass\Image\PhotoPlacement;

/**
 * Prueft die Positionen, die beim Verorten der Fotos einer Tour ankommen: eine
 * Liste von {id, latitude, longitude}. Breite und Laenge zusammen null heisst
 * "Position entfernen".
 *
 * Geprueft wird nur die Form. Ob die Fotos dem Absender gehoeren und an der
 * Tour haengen, entscheidet der Aufrufer.
 */
final class PhotoPositionList
{
    /** Mehr Fotos hat keine Person an einer Tour; die Grenze deckelt den Aufwand je Anfrage. */
    public const int MAX_ENTRIES = 2000;

    private const array LIMITS = ['latitude' => 90.0, 'longitude' => 180.0];

    /**
     * @return list<array{id: int, latitude: float, longitude: float}|array{id: int, latitude: null, longitude: null}>|null null, wenn die Eingabe unbrauchbar ist
     */
    public static function parse(mixed $entries): ?array
    {
        if (!\is_array($entries) || !array_is_list($entries)) {
            return null;
        }

        $count = \count($entries);

        if (0 === $count || self::MAX_ENTRIES < $count) {
            return null;
        }

        $positions = [];
        $seen = [];

        foreach ($entries as $entry) {
            if (!\is_array($entry) || 3 !== \count($entry) || !\array_key_exists('latitude', $entry) || !\array_key_exists('longitude', $entry)) {
                return null;
            }

            $id = $entry['id'] ?? null;

            if (!\is_int($id) || 0 >= $id || isset($seen[$id])) {
                return null;
            }

            $seen[$id] = true;

            if (null === $entry['latitude'] && null === $entry['longitude']) {
                $positions[] = ['id' => $id, 'latitude' => null, 'longitude' => null];

                continue;
            }

            $position = ['id' => $id];

            foreach (self::LIMITS as $field => $limit) {
                $value = $entry[$field];

                if (!\is_int($value) && !\is_float($value)) {
                    return null;
                }

                $value = (float) $value;

                // Exakt 0 wertet das Foto als "keine Angabe" (Photo::punktNachfuehren());
                // die Zahl stuende dann ohne Geometrie in der Zeile.
                if (!is_finite($value) || abs($value) > $limit || 0.0 === $value) {
                    return null;
                }

                $position[$field] = $value;
            }

            $positions[] = $position;
        }

        return $positions;
    }
}
