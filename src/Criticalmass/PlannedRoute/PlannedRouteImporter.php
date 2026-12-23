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
     * Der Normalizer sucht DTD und Punkte in den Rohbytes. In UTF-16, UTF-32 oder UTF-7
     * stehen sie dort anders, libxml läse die Datei trotzdem — solche Dateien schreibt
     * kein Planer, also werden sie abgelehnt.
     *
     * @throws PlannedRouteImportException
     */
    private function assertPlainEncoding(string $xml): void
    {
        $head = substr($xml, 0, 512);

        if (str_contains($xml, "\0") || str_starts_with($head, "\xFF\xFE") || str_starts_with($head, "\xFE\xFF")) {
            throw new PlannedRouteImportException(self::MESSAGE_UNREADABLE);
        }

        if (1 === preg_match('/<\?xml[^>]*\bencoding\s*=\s*["\']([^"\']*)["\']/i', $head, $match)
            && !in_array(strtolower(trim($match[1])), self::ASCII_COMPATIBLE_ENCODINGS, true)) {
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
