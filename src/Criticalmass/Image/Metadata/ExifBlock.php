<?php declare(strict_types=1);

namespace App\Criticalmass\Image\Metadata;

/**
 * Liest aus einem EXIF-Block (TIFF-Aufbau) nur, was fuer das Bereinigen noetig
 * ist, und baut einen, der nichts ausser der Drehkennung enthaelt.
 */
final class ExifBlock
{
    /** Vorspann des EXIF-Blocks in JPEG-Dateien. */
    public const string JPEG_PREFIX = "Exif\0\0";

    private const int TAG_ORIENTATION = 0x0112;
    private const int TAG_GPS = 0x8825;
    private const int TYPE_SHORT = 3;

    /**
     * TIFF-Kopf (Little Endian), ein Verzeichnis mit einem Eintrag: Orientation, SHORT.
     *
     * @return string|null null, wenn das Bild nicht gedreht angezeigt werden muss
     */
    public static function withOrientation(int $orientation): ?string
    {
        if ($orientation < 2 || $orientation > 8) {
            return null;
        }

        return "II*\0" . pack('V', 8) . pack('v', 1) . pack('vvVvv', self::TAG_ORIENTATION, self::TYPE_SHORT, 1, $orientation, 0) . pack('V', 0);
    }

    /**
     * @param string $tiff mit oder ohne den Vorspann aus JPEG-Dateien
     *
     * @return int 0 ohne lesbare Angabe
     */
    public static function orientation(string $tiff): int
    {
        $entry = self::entries($tiff)[self::TAG_ORIENTATION] ?? null;

        if (null === $entry || self::TYPE_SHORT !== $entry['type'] || $entry['value'] < 1 || $entry['value'] > 8) {
            return 0;
        }

        return $entry['value'];
    }

    public static function hasLocation(string $tiff): bool
    {
        return isset(self::entries($tiff)[self::TAG_GPS]);
    }

    /**
     * Die Eintraege des ersten Verzeichnisses. Ein beschaedigter Block ist kein
     * Fehler: Er wird ohnehin entfernt.
     *
     * @return array<int, array{type: int, value: int}> Kennung => Typ und erster SHORT-Wert
     */
    private static function entries(string $tiff): array
    {
        if (str_starts_with($tiff, self::JPEG_PREFIX)) {
            $tiff = substr($tiff, \strlen(self::JPEG_PREFIX));
        }

        [$short, $long] = match (substr($tiff, 0, 4)) {
            "II*\0" => ['v', 'V'],
            "MM\0*" => ['n', 'N'],
            default => [null, null],
        };

        if (null === $short || \strlen($tiff) < 8) {
            return [];
        }

        $offset = self::number($long, $tiff, 4, 4);

        if ($offset + 2 > \strlen($tiff)) {
            return [];
        }

        $count = self::number($short, $tiff, $offset, 2);
        $entries = [];

        for ($index = 0; $index < $count; ++$index) {
            $position = $offset + 2 + 12 * $index;

            if ($position + 12 > \strlen($tiff)) {
                break;
            }

            $entries[self::number($short, $tiff, $position, 2)] ??= [
                'type' => self::number($short, $tiff, $position + 2, 2),
                'value' => self::number($short, $tiff, $position + 8, 2),
            ];
        }

        return $entries;
    }

    private static function number(string $format, string $bytes, int $offset, int $length): int
    {
        $value = unpack($format, substr($bytes, $offset, $length));

        return \is_array($value) ? (int) $value[1] : 0;
    }
}
