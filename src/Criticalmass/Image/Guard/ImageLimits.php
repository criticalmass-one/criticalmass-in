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
 * Zwei Saetze: fuer neue Uploads und fuer das Berechnen von Fassungen aus dem
 * Bestand. Sie unterscheiden sich nur bei Animationen — sonst verloere ein
 * Bestandsbild, das vor diesen Grenzen hochgeladen wurde, seine noch nicht
 * berechneten Fassungen. Die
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

    /**
     * Einzelbilder duerfen so gross sein wie alles, was ImageMagick hier
     * ueberhaupt rechnet: Panoramen aus der Kamera-App (bis rund 16.000 px
     * breit), 108-MP-Aufnahmen (12.000 × 9.000) und 61-MP-Vollformat passten
     * nicht unter die frueheren 12.000 px / 60 MP. Groesseres scheitert an der
     * policy.xml und an ImagickResourceLimits ohnehin und wird deshalb gleich
     * beim Upload mit Meldung abgelehnt statt still ohne Fassung angenommen.
     * Strenger als beim Rechnen bleibt nur die Animation.
     */
    public static function upload(): self
    {
        return new self(16_000, 16_000, 120_000_000, 100, 100_000_000);
    }

    public static function rendering(): self
    {
        return new self(16_000, 16_000, 120_000_000, 100, 150_000_000);
    }
}
