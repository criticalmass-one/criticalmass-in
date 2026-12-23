<?php declare(strict_types=1);

namespace App\Criticalmass\Activity\StravaExport;

use App\Criticalmass\Activity\RecordedNumbers;
use App\Criticalmass\Activity\TimeWindow;

/**
 * Liest die activities.csv aus Stravas Kontoexport („Deine Daten anfordern“).
 *
 * Strava übersetzt die Spaltenköpfe in die Sprache des Kontos, die Reihenfolge der
 * ersten Spalten bleibt aber gleich: Nummer, Datum, Name, Art. Die Spalte mit der Datei
 * wandert zwischen den Export-Fassungen — sie wird deshalb am Inhalt erkannt
 * („activities/123.fit.gz“), nicht an der Überschrift.
 *
 * Dauer und Strecke stehen zweimal in der Liste: vorn gerundet in der Schreibweise des
 * Kontos, weiter hinten zusammen mit den übrigen Kennzahlen in Sekunden und Metern. Dieser
 * hintere Block gilt nur, wenn seine Überschriften die vorderen wiederholen.
 */
class StravaExportReader
{
    private const int COLUMN_ID = 0;
    private const int COLUMN_DATE = 1;
    private const int COLUMN_NAME = 2;
    private const int COLUMN_TYPE = 3;
    private const int COLUMN_ROUNDED_ELAPSED = 5;
    private const int COLUMN_ROUNDED_DISTANCE = 6;
    private const int COLUMN_ELAPSED = 15;
    private const int COLUMN_MOVING = 16;
    private const int COLUMN_DISTANCE = 17;
    private const int COLUMN_MAX_SPEED = 18;
    private const int COLUMN_AVERAGE_SPEED = 19;
    private const int COLUMN_ELEVATION_GAIN = 20;

    /** Deutsch und Englisch, beides UTC. */
    private const array DATE_FORMATS = ['!d.m.Y, H:i:s', '!M j, Y, g:i:s A'];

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
            $header = fgetcsv($handle, null, ',', '"', '') ?: [];
            $hasNumbers = isset($header[self::COLUMN_ELEVATION_GAIN])
                && $header[self::COLUMN_ELAPSED] === $header[self::COLUMN_ROUNDED_ELAPSED]
                && $header[self::COLUMN_DISTANCE] === $header[self::COLUMN_ROUNDED_DISTANCE];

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
                    self::window($row),
                    $hasNumbers ? self::numbers($row) : new RecordedNumbers(),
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

    /**
     * @param array<int, string|null> $row
     */
    private static function window(array $row): ?TimeWindow
    {
        $elapsed = self::number($row, self::COLUMN_ROUNDED_ELAPSED);

        if (null === $elapsed || $elapsed <= 0) {
            return null;
        }

        foreach (self::DATE_FORMATS as $format) {
            // Neuere englische Exporte trennen AM/PM mit einem schmalen Leerzeichen ab.
            $date = \DateTimeImmutable::createFromFormat($format, (string) preg_replace('/\s+/u', ' ', trim((string) ($row[self::COLUMN_DATE] ?? ''))), new \DateTimeZone('UTC'));

            if (false !== $date) {
                return new TimeWindow($date->getTimestamp(), $date->getTimestamp() + (int) round($elapsed));
            }
        }

        return null;
    }

    /**
     * @param array<int, string|null> $row
     */
    private static function numbers(array $row): RecordedNumbers
    {
        $elapsed = self::number($row, self::COLUMN_ROUNDED_ELAPSED);
        $moving = self::number($row, self::COLUMN_MOVING);
        $distance = self::number($row, self::COLUMN_DISTANCE);
        $averageSpeed = self::number($row, self::COLUMN_AVERAGE_SPEED);
        $maxSpeed = self::number($row, self::COLUMN_MAX_SPEED);

        // Einzelnen alten Aktivitäten fehlt die Dauer; Strava schreibt dann 0.
        return new RecordedNumbers(
            distance: null !== $distance ? $distance / 1000 : null,
            elapsedSeconds: $elapsed > 0 ? (int) round($elapsed) : null,
            movingSeconds: $moving > 0 ? (int) round($moving) : null,
            elevationGain: self::number($row, self::COLUMN_ELEVATION_GAIN),
            averageSpeed: null !== $averageSpeed ? $averageSpeed * 3.6 : null,
            maxSpeed: null !== $maxSpeed ? $maxSpeed * 3.6 : null,
        );
    }

    /**
     * @param array<int, string|null> $row
     */
    private static function number(array $row, int $column): ?float
    {
        $value = $row[$column] ?? null;

        return is_numeric($value) && (float) $value >= 0 ? (float) $value : null;
    }

    private static function value(?string $value): ?string
    {
        return null !== $value && '' !== trim($value) ? trim($value) : null;
    }
}
