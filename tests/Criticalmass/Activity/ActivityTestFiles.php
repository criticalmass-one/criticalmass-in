<?php declare(strict_types=1);

namespace Tests\Criticalmass\Activity;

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
     * @param list<array{id: string, name: string, type: string, file: ?string, content?: string}> $activities
     */
    public static function stravaExport(array $activities): string
    {
        $directory = sys_get_temp_dir() . '/strava-export-' . uniqid('', true);
        mkdir($directory . '/activities', 0o777, true);

        // Deutsche Kopfzeile, wie Strava sie für ein deutsches Konto schreibt.
        $rows = [['Aktivitäts-ID', 'Aktivitätsdatum', 'Name der Aktivität', 'Aktivitätsart', 'Aktivitätsbeschreibung', 'Verstrichene Zeit', 'Distanz', 'Max. Herzfrequenz', 'Relative Leistung', 'Pendeln', 'Private Notiz', 'Ausrüstung', 'Dateiname']];

        foreach ($activities as $activity) {
            $rows[] = [$activity['id'], '3. Mai 2026, 08:00:00', $activity['name'], $activity['type'], '', '1800', '5,0', '', '', 'false', '', '', $activity['file'] ?? ''];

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
