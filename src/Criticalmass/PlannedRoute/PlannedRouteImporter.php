<?php declare(strict_types=1);

namespace App\Criticalmass\PlannedRoute;

use App\Criticalmass\Activity\GpxPointReader;
use App\Criticalmass\Geo\TrackFile\TrackFileNormalizer;
use App\Criticalmass\MassTrackImport\UploadedTrackCandidate\TrackFileFormat;
use App\Entity\PlannedRoute;
use App\Entity\User;

/**
 * Macht aus einer GPX-Datei (auch als .gpx.gz) eine private Route: liest den Verlauf,
 * dünnt ihn aus und rechnet Länge und Anstieg. Die Datei selbst wird nicht aufbewahrt.
 *
 * Nur GPX: Kurs-Dateien in TCX haben keine `Activity`, an der der Umwandler hängt, und
 * FIT-Kurse sind ungeprüft. Der TrackFileNormalizer wandelt beide nach Dateiname um —
 * deshalb fällt hier die Entscheidung, bevor er die Datei bekommt.
 *
 * Gibt die Route zurück, ohne sie zu speichern.
 */
class PlannedRouteImporter
{
    public const string MESSAGE_NOT_GPX = 'Bitte wähle eine GPX-Datei.';
    public const string MESSAGE_UNREADABLE = 'Die Datei ist kein lesbares GPX.';
    public const string MESSAGE_EMPTY = 'Die Datei enthält keinen Verlauf.';

    /**
     * Was die Formulare annehmen, bevor die Datei hier ankommt — einmal für alle, die
     * diesen Importer füttern (private Route und Routenverlauf einer Tour).
     */
    public const string UPLOAD_MAX_SIZE = '20M';
    public const array UPLOAD_MIME_TYPES = ['application/gpx+xml', 'application/xml', 'text/xml', 'text/plain', 'application/gzip', 'application/x-gzip'];
    public const string UPLOAD_ACCEPT = '.gpx,.gz,application/gpx+xml';

    private const string DEFAULT_TITLE = 'Route';

    /** Zeichensätze, in denen `<!DOCTYPE` Byte für Byte so dasteht, wie der Normalizer es sucht. */
    private const array ASCII_COMPATIBLE_ENCODINGS = ['utf-8', 'utf8', 'us-ascii', 'ascii', 'iso-8859-1', 'iso-8859-15', 'windows-1252'];

    public function __construct(
        private readonly TrackFileNormalizer $normalizer,
        private readonly GpxPointReader $gpxReader,
        private readonly RoutePointReader $routeReader,
    ) {
    }

    /**
     * @throws PlannedRouteImportException
     */
    public function import(User $user, string $filePath, string $originalName, ?string $title = null): PlannedRoute
    {
        $format = TrackFileFormat::detect($originalName);

        if (null !== $format && 'gpx' !== $format) {
            throw new PlannedRouteImportException(self::MESSAGE_NOT_GPX);
        }

        try {
            $gpxXml = $this->normalizer->normalize($filePath, $originalName)->gpxXml;
        } catch (\RuntimeException $exception) {
            // Für GPX wirft der Normalizer nur eigene Meldungen (Größe, Punkte, DTD).
            throw new PlannedRouteImportException($exception->getMessage(), 0, $exception);
        }

        $this->assertPlainEncoding($gpxXml);

        try {
            $gpxFile = $this->gpxReader->parse($gpxXml);
        } catch (\Throwable $exception) {
            throw new PlannedRouteImportException(self::MESSAGE_UNREADABLE, 0, $exception);
        }

        $parsed = $this->routeReader->read($gpxFile);

        if (count($parsed->points) < 2) {
            throw new PlannedRouteImportException(self::MESSAGE_EMPTY);
        }

        $points = RoutePointReducer::fit($parsed->points, PlannedRoute::MAX_POINTS);
        $distance = RouteGeometry::distanceKm($points);

        if ($distance <= 0.0) {
            throw new PlannedRouteImportException(self::MESSAGE_EMPTY);
        }

        $elevationGain = RouteGeometry::elevationGain($points);

        return (new PlannedRoute())
            ->setUser($user)
            ->setTitle($this->title($title, $parsed->name, $originalName))
            ->setPolyline(RouteGeometry::encodePolyline($points))
            ->setElevations(RouteGeometry::elevations($points))
            ->setDistance(round($distance, 3))
            ->setElevationGain(null !== $elevationGain ? round($elevationGain, 1) : null)
            ->setSource(PlannedRoute::SOURCE_IMPORT);
    }

    /**
     * Der Normalizer sucht DTD und Punkte in den Rohbytes. In UTF-16, UTF-32, UTF-7 oder
     * EBCDIC stehen sie dort anders, libxml läse die Datei trotzdem — solche Dateien
     * schreibt kein Planer, also werden sie abgelehnt.
     *
     * libxml wählt den Zeichensatz auf zwei Wegen, und beide werden hier nachvollzogen:
     * an den ersten Bytes (BOM, UTF-16/-32 ohne BOM, EBCDIC) und an der Angabe in der
     * XML-Deklaration, wie lang die auch ist. Im Zweifel wird abgelehnt.
     *
     * @throws PlannedRouteImportException
     */
    private function assertPlainEncoding(string $xml): void
    {
        $start = str_starts_with($xml, "\xEF\xBB\xBF") ? 3 : 0;
        $start += strspn($xml, " \t\r\n", $start);

        // Ein ASCII-„<“ am Anfang und kein Nullbyte: Damit scheiden UTF-16, UTF-32 und EBCDIC aus.
        if (str_contains($xml, "\0") || '<' !== ($xml[$start] ?? '')) {
            throw new PlannedRouteImportException(self::MESSAGE_UNREADABLE);
        }

        if (0 !== substr_compare($xml, '<?xml', $start, 5, true)) {
            return;
        }

        $end = strpos($xml, '?>', $start);

        if (false === $end) {
            throw new PlannedRouteImportException(self::MESSAGE_UNREADABLE);
        }

        $declaration = substr($xml, $start, $end - $start);
        $mentions = substr_count(strtolower($declaration), 'encoding');

        if (0 === $mentions) {
            return;
        }

        if (1 !== $mentions
            || 1 !== preg_match('/\sencoding\s*=\s*(["\'])([A-Za-z][A-Za-z0-9._-]*)\1/', $declaration, $match)
            || !in_array(strtolower($match[2]), self::ASCII_COMPATIBLE_ENCODINGS, true)) {
            throw new PlannedRouteImportException(self::MESSAGE_UNREADABLE);
        }
    }

    /**
     * Titel aus dem Formular, sonst der Name aus der Datei, sonst der Dateiname.
     */
    private function title(?string $title, ?string $name, string $originalName): string
    {
        foreach ([$title, $name, $this->nameFromFile($originalName)] as $candidate) {
            $candidate = PlannedRoute::cleanTitle((string) $candidate);

            if ('' !== $candidate) {
                return $candidate;
            }
        }

        return self::DEFAULT_TITLE;
    }

    private function nameFromFile(string $originalName): string
    {
        $name = basename(str_replace('\\', '/', $originalName));

        return (string) preg_replace('/(\.gpx)?(\.gz)?$/i', '', $name);
    }
}
