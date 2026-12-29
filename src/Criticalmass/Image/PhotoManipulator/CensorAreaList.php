<?php declare(strict_types=1);

namespace App\Criticalmass\Image\PhotoManipulator;

/**
 * Prueft die Bereiche, die ein Foto unkenntlich machen sollen (F31).
 *
 * Jeder Bereich kopiert das ganze Bild einmal; eine unbegrenzte Liste band den
 * Server beliebig lange. Koordinaten beziehen sich auf die uebergebene Breite
 * (die des Bildes, auf dem die Flaechen markiert wurden).
 */
final class CensorAreaList
{
    public const int MAX_AREAS = 50;
    public const int MAX_DISPLAY_WIDTH = 10000;

    /**
     * @return list<array{x: float, y: float, width: float, height: float}>|null null, wenn die Eingabe unbrauchbar ist
     */
    public static function parse(mixed $areaDataList, int $displayWidth): ?array
    {
        if (0 >= $displayWidth || self::MAX_DISPLAY_WIDTH < $displayWidth) {
            return null;
        }

        if (!\is_array($areaDataList) || !array_is_list($areaDataList)) {
            return null;
        }

        $count = \count($areaDataList);

        if (0 === $count || self::MAX_AREAS < $count) {
            return null;
        }

        $areas = [];

        foreach ($areaDataList as $areaData) {
            if (!\is_array($areaData)) {
                return null;
            }

            $area = [];

            foreach (['x', 'y', 'width', 'height'] as $key) {
                $value = $areaData[$key] ?? null;

                if (!\is_int($value) && !\is_float($value)) {
                    return null;
                }

                $value = (float) $value;

                if (!is_finite($value) || 0 > $value || self::MAX_DISPLAY_WIDTH * 10 < $value) {
                    return null;
                }

                $area[$key] = $value;
            }

            if (0.0 >= $area['width'] || 0.0 >= $area['height'] || $area['x'] >= $displayWidth) {
                return null;
            }

            $areas[] = $area;
        }

        return $areas;
    }
}
