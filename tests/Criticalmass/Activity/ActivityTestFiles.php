<?php declare(strict_types=1);

namespace Tests\Criticalmass\Activity;

use Tests\Criticalmass\Geo\FitService\FitFileBuilder;

/**
 * Baut Aufzeichnungen und einen Strava-Export für Tests.
 */
final class ActivityTestFiles
{
    /**
     * Eine halbe Stunde geradeaus nach Norden, rund 5 km, jede Datei mit eigenem Inhalt.
     */
    public static function gpx(string $start = '2026-05-03 08:00:00', bool $heartRate = false, ?string $type = null, ?int $watts = null): string
    {
        $time = new \DateTime($start, new \DateTimeZone('UTC'));
        $xml = sprintf('<?xml version="1.0" encoding="UTF-8"?><gpx version="1.1" creator="test-%s" xmlns="http://www.topografix.com/GPX/1/1" xmlns:gpxtpx="http://www.garmin.com/xmlschemas/TrackPointExtension/v1"><trk><name>Aus der Datei</name>', uniqid('', true));

        if (null !== $type) {
            $xml .= sprintf('<type>%s</type>', $type);
        }

        $xml .= '<trkseg>';

        for ($i = 0; $i <= 60; ++$i) {
            $xml .= sprintf('<trkpt lat="%.6f" lon="%.6f"><ele>%d</ele><time>%s</time>', 53.25 + $i * 0.00075, 10.41, 20 + $i, $time->format('Y-m-d\TH:i:s\Z'));

            if ($heartRate) {
                $xml .= sprintf('<extensions><gpxtpx:TrackPointExtension><gpxtpx:hr>%d</gpxtpx:hr></gpxtpx:TrackPointExtension></extensions>', 120 + $i % 20);
            }

            if (null !== $watts) {
                $xml .= sprintf('<extensions><power>%d</power></extensions>', $watts);
            }

            $xml .= '</trkpt>';
            $time->modify(null !== $watts ? '+10 seconds' : '+30 seconds');
        }

        return $xml . '</trkseg></trk></gpx>';
    }

    /**
     * Zehn Minuten auf der Rolle als FIT: Puls, Trittfrequenz, Tempo (36 km/h) und Leistung, keine Lage.
     */
    public static function indoorFit(string $start = '2026-01-10 18:00:00', int $watts = 220): string
    {
        $fitStart = (new \DateTime($start, new \DateTimeZone('UTC')))->getTimestamp() - FitFileBuilder::FIT_EPOCH_OFFSET;
        $body = '';

        for ($second = 0; $second <= 600; ++$second) {
            $body .= "\x00" . pack('VCCvv', $fitStart + $second, 140, 90, 10000, $watts);
        }

        return (new FitFileBuilder())
            ->definition(0, 20, [[253, 4, 0x86], [3, 1, 0x02], [4, 1, 0x02], [6, 2, 0x84], [7, 2, 0x84]])
            ->raw($body)
            ->build();
    }

    /**
     * @param list<array{id: string, name: string, type: string, file: ?string, content?: string, date?: string, stats?: array{elapsed: int, moving: int, meters: float, max: float, average: float, elevation: float}}> $activities
     */
    public static function stravaExport(array $activities): string
    {
        $directory = sys_get_temp_dir() . '/strava-export-' . uniqid('', true);
        mkdir($directory . '/activities', 0o777, true);

        // Deutsche Kopfzeile, wie Strava sie für ein deutsches Konto schreibt.
        $rows = [['Aktivitäts-ID', 'Aktivitätsdatum', 'Name der Aktivität', 'Aktivitätsart', 'Aktivitätsbeschreibung', 'Verstrichene Zeit', 'Distanz', 'Max. Herzfrequenz', 'Relative Leistung', 'Pendeln', 'Private Notiz', 'Ausrüstung', 'Dateiname', 'Sportlergewicht', 'Fahrradgewicht', 'Verstrichene Zeit', 'Bewegungszeit', 'Distanz', 'Höchstgeschw.', 'Durchschnittliche Geschwindigkeit', 'Höhenzunahme']];

        foreach ($activities as $activity) {
            $stats = $activity['stats'] ?? null;
            $rows[] = [
                $activity['id'], $activity['date'] ?? '3. Mai 2026, 08:00:00', $activity['name'], $activity['type'], '', (string) ($stats['elapsed'] ?? 1800), '5,0', '', '', 'false', '', '', $activity['file'] ?? '',
                '', '', ...(null !== $stats ? array_map(strval(...), [$stats['elapsed'], $stats['moving'], $stats['meters'], $stats['max'], $stats['average'], $stats['elevation']]) : array_fill(0, 6, '')),
            ];

            if (isset($activity['content'], $activity['file'])) {
                file_put_contents($directory . '/' . $activity['file'], $activity['content']);
            }
        }

        $handle = fopen($directory . '/activities.csv', 'w');

        foreach ($rows as $row) {
            fputcsv($handle, $row, ',', '"', '');
        }

        fclose($handle);

        return $directory;
    }

    public static function remove(string $directory): void
    {
        foreach (glob($directory . '/activities/*') ?: [] as $file) {
            unlink($file);
        }

        @rmdir($directory . '/activities');
        @unlink($directory . '/activities.csv');
        @rmdir($directory);
    }
}
