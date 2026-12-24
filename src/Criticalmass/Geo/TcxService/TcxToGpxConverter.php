<?php declare(strict_types=1);

namespace App\Criticalmass\Geo\TcxService;

use App\Criticalmass\Geo\GpxService\TrackPointSensors;
use App\Criticalmass\Geo\TrackFile\NoGpsPointsException;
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
 *
 * Der Konverter prüft selbst nichts: Kodierung, DTD-Sperre und Zählgrenzen liegen im
 * TrackFileNormalizer. Deshalb nimmt er nur Text entgegen, den der Normalizer schon
 * geprüft hat, und liest keine Datei selbst.
 */
class TcxToGpxConverter
{
    /**
     * Was vor dem Parsen vom Dateianfang entfernt wird — die Zeichen, die ltrim() auch ohne
     * Angabe entfernt. TrackFileNormalizer::assertXmlEncoding() überspringt genau diese
     * Zeichen, bevor es die XML-Deklaration sucht: Geprüft werden muss, was beim Parser
     * ankommt. Wer hier mehr entfernt (etwa ein BOM), muss die Prüfung dort nachziehen.
     */
    public const string LEADING_PADDING = " \n\r\t\v\x00";

    private const string NAMESPACE = 'http://www.garmin.com/xmlschemas/TrainingCenterDatabase/v2';

    public function convertStringToGpxFile(string $content): GpxFile
    {
        return $this->convert($content, true);
    }

    /**
     * Alle Messpunkte ohne Lage, für Aufzeichnungen ohne GPS. Nur im Speicher zu
     * gebrauchen: Als GPX geschrieben wäre das Ergebnis ungültig.
     */
    public function convertStringToSensorFile(string $content): GpxFile
    {
        return $this->convert($content, false);
    }

    private function convert(string $content, bool $withPosition): GpxFile
    {
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadXML(ltrim($content, self::LEADING_PADDING), LIBXML_NONET);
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

            if ('' === $time || ($withPosition && ('' === $latitude || '' === $longitude))) {
                continue;
            }

            try {
                $dateTime = new \DateTime($time);
            } catch (\Exception) {
                continue;
            }

            $altitude = $xpath->evaluate('string(tcx:AltitudeMeters)', $trackpoint);

            $point = new Point(Point::TRACKPOINT);

            if ($withPosition) {
                $point->latitude = (float) $latitude;
                $point->longitude = (float) $longitude;
            }

            $point->elevation = '' !== $altitude ? (float) $altitude : null;
            $point->time = $dateTime->setTimezone(new \DateTimeZone('UTC'));

            TrackPointSensors::apply(
                $point,
                heartRate: $this->number($xpath, 'tcx:HeartRateBpm/tcx:Value', $trackpoint),
                cadence: $this->number($xpath, 'tcx:Cadence', $trackpoint),
                speedMetersPerSecond: $this->number($xpath, 'tcx:Extensions/*/*[local-name()="Speed"]', $trackpoint),
                power: $this->number($xpath, 'tcx:Extensions/*/*[local-name()="Watts"]', $trackpoint),
            );

            $points[] = $point;
        }

        if ([] === $points) {
            throw $withPosition
                ? new NoGpsPointsException('Die TCX-Datei enthält keine GPS-Punkte.')
                : new \RuntimeException('Die TCX-Datei enthält keine Messpunkte.');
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

    private function number(\DOMXPath $xpath, string $expression, \DOMNode $context): ?float
    {
        $value = trim((string) $xpath->evaluate(sprintf('string(%s)', $expression), $context));

        return is_numeric($value) ? (float) $value : null;
    }
}
