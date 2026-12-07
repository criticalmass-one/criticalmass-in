<?php declare(strict_types=1);

namespace App\Criticalmass\Geo\TcxService;

use phpGPX\Models\GpxFile;
use phpGPX\Models\Metadata;
use phpGPX\Models\Point;
use phpGPX\Models\Segment;
use phpGPX\Models\Track as GpxTrack;

/**
 * Wandelt eine Garmin-TCX-Datei in ein GpxFile, wie es der FIT-Konverter auch tut.
 *
 * Strava legt im Gesamtexport manche Originale als TCX ab — oft mit Leerzeichen vor der
 * XML-Deklaration, an denen ein strenger Parser scheitert.
 */
class TcxToGpxConverter
{
    private const string NAMESPACE = 'http://www.garmin.com/xmlschemas/TrainingCenterDatabase/v2';

    public function convertFileToGpxFile(string $tcxFilePath): GpxFile
    {
        $content = file_get_contents($tcxFilePath);

        if (false === $content) {
            throw new \RuntimeException('Die TCX-Datei konnte nicht gelesen werden.');
        }

        return $this->convertStringToGpxFile($content);
    }

    public function convertStringToGpxFile(string $content): GpxFile
    {
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadXML(ltrim($content), LIBXML_NONET);
        libxml_use_internal_errors($previous);

        if (!$loaded) {
            throw new \RuntimeException('Die TCX-Datei ist kein gültiges XML.');
        }

        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('tcx', self::NAMESPACE);

        $activity = $xpath->query('//tcx:Activities/tcx:Activity')->item(0);

        if (!$activity instanceof \DOMElement) {
            throw new \RuntimeException('Die TCX-Datei enthält keine Aktivität.');
        }

        $points = [];

        foreach ($xpath->query('.//tcx:Trackpoint', $activity) ?: [] as $trackpoint) {
            $time = $xpath->evaluate('string(tcx:Time)', $trackpoint);
            $latitude = $xpath->evaluate('string(tcx:Position/tcx:LatitudeDegrees)', $trackpoint);
            $longitude = $xpath->evaluate('string(tcx:Position/tcx:LongitudeDegrees)', $trackpoint);

            if ('' === $time || '' === $latitude || '' === $longitude) {
                continue;
            }

            try {
                $dateTime = new \DateTime($time);
            } catch (\Exception) {
                continue;
            }

            $altitude = $xpath->evaluate('string(tcx:AltitudeMeters)', $trackpoint);

            $point = new Point(Point::TRACKPOINT);
            $point->latitude = (float) $latitude;
            $point->longitude = (float) $longitude;
            $point->elevation = '' !== $altitude ? (float) $altitude : null;
            $point->time = $dateTime->setTimezone(new \DateTimeZone('UTC'));

            $points[] = $point;
        }

        if ([] === $points) {
            throw new \RuntimeException('Die TCX-Datei enthält keine GPS-Punkte.');
        }

        $segment = new Segment();
        $segment->points = $points;

        $gpxTrack = new GpxTrack();
        $gpxTrack->segments[] = $segment;

        $sport = $activity->getAttribute('Sport');
        $gpxTrack->type = '' !== $sport ? $sport : null;

        $notes = trim((string) $xpath->evaluate('string(tcx:Notes)', $activity));
        $gpxTrack->name = '' !== $notes ? $notes : null;

        $gpxFile = new GpxFile();
        $gpxFile->metadata = new Metadata();
        $gpxFile->metadata->time = clone $points[0]->time;
        $gpxFile->tracks[] = $gpxTrack;

        return $gpxFile;
    }
}
