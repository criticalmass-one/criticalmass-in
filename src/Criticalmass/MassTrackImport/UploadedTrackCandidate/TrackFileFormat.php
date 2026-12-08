<?php declare(strict_types=1);

namespace App\Criticalmass\MassTrackImport\UploadedTrackCandidate;

/**
 * Erkennt das Format einer hochgeladenen Track-Datei am Namen, auch gzip-gepackt
 * (`123.fit.gz`, wie Strava die Originale im Gesamtexport ablegt).
 */
final class TrackFileFormat
{
    public const array FORMATS = ['gpx', 'fit', 'tcx'];

    /** Größer darf eine entpackte Datei nicht werden; schützt vor Zip-Bomben. */
    private const int MAX_DECOMPRESSED_BYTES = 100 * 1024 * 1024;

    public static function detect(string $originalName): ?string
    {
        $name = strtolower($originalName);

        if (str_ends_with($name, '.gz')) {
            $name = substr($name, 0, -3);
        }

        $extension = pathinfo($name, PATHINFO_EXTENSION);

        return in_array($extension, self::FORMATS, true) ? $extension : null;
    }

    public static function isCompressed(string $originalName): bool
    {
        return str_ends_with(strtolower($originalName), '.gz');
    }

    /**
     * Entpackt in eine temporäre Datei; der Aufrufer löscht sie.
     */
    public static function decompress(string $filePath): string
    {
        $source = @gzopen($filePath, 'rb');

        if (false === $source) {
            throw new \RuntimeException('Die gepackte Datei konnte nicht geöffnet werden.');
        }

        $target = tempnam(sys_get_temp_dir(), 'track_gz_');

        if (false === $target) {
            gzclose($source);

            throw new \RuntimeException('Für das Entpacken fehlt eine temporäre Datei.');
        }

        $handle = fopen($target, 'wb');
        $written = 0;

        try {
            while (!gzeof($source)) {
                $chunk = gzread($source, 1024 * 1024);

                if (false === $chunk) {
                    throw new \RuntimeException('Die gepackte Datei ist beschädigt.');
                }

                $written += strlen($chunk);

                if ($written > self::MAX_DECOMPRESSED_BYTES) {
                    throw new \RuntimeException('Die entpackte Datei ist zu groß.');
                }

                fwrite($handle, $chunk);
            }
        } catch (\RuntimeException $exception) {
            fclose($handle);
            gzclose($source);
            @unlink($target);

            throw $exception;
        }

        fclose($handle);
        gzclose($source);

        return $target;
    }
}
