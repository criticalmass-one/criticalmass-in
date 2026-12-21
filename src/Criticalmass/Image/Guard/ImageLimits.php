<?php declare(strict_types=1);

namespace App\Criticalmass\Image\Guard;

/**
 * Grenzen fuer Bilder, die die App annimmt und berechnet (Fund G2 der
 * Sicherheitspruefung vom 21.12.2026).
 *
 * Eine Bilddatei sagt nichts ueber den Speicher, den ihre Berechnung kostet:
 * ein PNG von wenigen hundert Kilobyte kann 10.000 × 10.000 Pixel haben, ein
 * GIF von wenigen Kilobyte Hunderte Einzelbilder. ImageMagick legt beim
 * Verkleinern fuer jedes Einzelbild die volle Leinwand an (coalesceImages).
 *
 * Zwei Saetze: streng fuer neue Uploads, etwas weiter fuer das Berechnen von
 * Fassungen aus dem Bestand — sonst verloere ein grosses Foto, das vor diesen
 * Grenzen hochgeladen wurde, seine noch nicht berechneten Fassungen. Die
 * Seitenlaenge 16.000 entspricht der policy.xml des Servers, darueber scheitert
 * ImageMagick ohnehin.
 */
final readonly class ImageLimits
{
    public function __construct(
        public int $maxWidth,
        public int $maxHeight,
        public int $maxPixels,
        /** Einzelbilder einer Animation (GIF, WebP). */
        public int $maxFrames,
        /** Leinwand × Einzelbilder: so viel legt ImageMagick beim Verkleinern an. */
        public int $maxAnimationPixels,
    ) {
    }

    /** 60 Megapixel lassen die 48- und 50-Megapixel-Fotos heutiger Telefone durch. */
    public static function upload(): self
    {
        return new self(12_000, 12_000, 60_000_000, 100, 100_000_000);
    }

    public static function rendering(): self
    {
        return new self(16_000, 16_000, 120_000_000, 100, 150_000_000);
    }
}
