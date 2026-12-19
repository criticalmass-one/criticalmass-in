<?php declare(strict_types=1);

namespace App\Criticalmass\Activity\StravaExport;

/**
 * Liest die activities.csv aus Stravas Kontoexport („Deine Daten anfordern“).
 *
 * Strava übersetzt die Spaltenköpfe in die Sprache des Kontos, die Reihenfolge der
 * ersten Spalten bleibt aber gleich: Nummer, Datum, Name, Art. Die Spalte mit der Datei
 * wandert zwischen den Export-Fassungen — sie wird deshalb am Inhalt erkannt
 * („activities/123.fit.gz“), nicht an der Überschrift.
 */
class StravaExportReader
{
    private const int COLUMN_ID = 0;
    private const int COLUMN_NAME = 2;
    private const int COLUMN_TYPE = 3;

    /**
     * @return \Generator<int, StravaExportEntry>
     *
     * @throws \RuntimeException wenn das Verzeichnis kein Strava-Export ist
     */
    public function read(string $directory): \Generator
    {
        $directory = rtrim($directory, '/');
        $handle = @fopen($directory . '/activities.csv', 'r');

        if (false === $handle) {
            throw new \RuntimeException(sprintf('In %s liegt keine activities.csv — ist das der entpackte Strava-Export?', $directory));
        }

        try {
            // Kopfzeile
            fgetcsv($handle, null, ',', '"', '');

            while (false !== ($row = fgetcsv($handle, null, ',', '"', ''))) {
                $activityId = trim((string) ($row[self::COLUMN_ID] ?? ''));

                if (!ctype_digit($activityId)) {
                    continue;
                }

                yield new StravaExportEntry(
                    $activityId,
                    self::value($row[self::COLUMN_NAME] ?? null),
                    self::value($row[self::COLUMN_TYPE] ?? null),
                    $this->findFile($directory, $row),
                );
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param array<int, string|null> $row
     */
    private function findFile(string $directory, array $row): ?string
    {
        foreach ($row as $value) {
            if (null === $value || !preg_match('#^activities/[^/]+$#', $value)) {
                continue;
            }

            $path = $directory . '/' . $value;

            return is_file($path) ? $path : null;
        }

        return null;
    }

    private static function value(?string $value): ?string
    {
        return null !== $value && '' !== trim($value) ? trim($value) : null;
    }
}
