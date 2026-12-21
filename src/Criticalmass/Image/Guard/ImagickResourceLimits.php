<?php declare(strict_types=1);

namespace App\Criticalmass\Image\Guard;

/**
 * Ressourcengrenzen fuer ImageMagick in dieser Anwendung, unabhaengig von der
 * policy.xml des Servers (Fund G2 der Sicherheitspruefung vom 21.12.2026).
 *
 * Imagick::setResourceLimit() kann die Grenzen der policy.xml nur senken,
 * nicht heben; es gilt fuer den ganzen Prozess. Aufgerufen wird es einmal je
 * Anfrage bzw. Befehl (ImagickResourceLimitSubscriber) und zusaetzlich vor
 * jeder eigenen Imagick-Nutzung, damit auch ein Aufruf ausserhalb des Kernels
 * begrenzt ist.
 */
final class ImagickResourceLimits
{
    private const int MEMORY_BYTES = 256 * 1024 * 1024;
    private const int MAP_BYTES = 512 * 1024 * 1024;
    private const int DISK_BYTES = 1024 * 1024 * 1024;
    /** Wie die policy.xml des Servers und ImageLimits::rendering(). */
    private const int MAX_SIDE = 16_000;
    /** Ab dieser Flaeche lagert ImageMagick den Pixelcache auf die Platte aus. */
    private const int AREA_PIXELS = 60_000_000;
    private const int MAX_LIST_LENGTH = 100;

    private static bool $applied = false;

    /**
     * Bewusst ohne RESOURCETYPE_TIME: ImageMagick misst diese Grenze nicht je
     * Bild, sondern ab dem ersten Pixelcache des Prozesses (cache.c,
     * cache_epoch) und beendet ihn danach mit einem fatalen
     * TimeLimitExceeded. Ein FPM-Prozess, der laenger als die Grenze lebt,
     * stuerbe bei seiner naechsten Bildoperation. Die Laufzeit begrenzen
     * max_execution_time und request_terminate_timeout von FPM.
     *
     * @return array<string, int> Name der Imagick-Konstante => Grenze
     */
    public static function limits(): array
    {
        return [
            'RESOURCETYPE_MEMORY' => self::MEMORY_BYTES,
            'RESOURCETYPE_MAP' => self::MAP_BYTES,
            'RESOURCETYPE_AREA' => self::AREA_PIXELS,
            'RESOURCETYPE_DISK' => self::DISK_BYTES,
            'RESOURCETYPE_WIDTH' => self::MAX_SIDE,
            'RESOURCETYPE_HEIGHT' => self::MAX_SIDE,
            'RESOURCETYPE_LISTLENGTH' => self::MAX_LIST_LENGTH,
        ];
    }

    public static function apply(): void
    {
        if (self::$applied || !\extension_loaded('imagick')) {
            return;
        }

        self::$applied = true;

        foreach (self::limits() as $name => $value) {
            // WIDTH, HEIGHT und LISTLENGTH kennt Imagick nur mit neueren ImageMagick-Versionen.
            if (!\defined(\Imagick::class . '::' . $name)) {
                continue;
            }

            try {
                \Imagick::setResourceLimit(\constant(\Imagick::class . '::' . $name), $value);
            } catch (\Throwable) {
                // Eine Grenze, die ImageMagick nicht annimmt, laesst die policy.xml stehen.
            }
        }
    }
}
