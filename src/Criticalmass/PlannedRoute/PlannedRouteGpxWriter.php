<?php declare(strict_types=1);

namespace App\Criticalmass\PlannedRoute;

use App\Entity\PlannedRoute;

/**
 * Schreibt einen Routenverlauf als GPX 1.1 zum Nachfahren: ein `<trk>` mit Namen, ein
 * `<trkseg>`, Höhe nur, wo sie bekannt ist, und keine Zeit — eine Route ist keine
 * Aufzeichnung. Die Lage der Punkte ist die gespeicherte; Höhen an kurzen Lücken
 * (Stützpunkte neben dem gerechneten Verlauf) sind ergänzt, siehe
 * `RouteGeometry::fillElevationGaps()`. Das gilt für jeden, der hier schreiben lässt:
 * Download, Datenexport und das öffentliche GPX eines Tourverlaufs.
 *
 * Höchstens 10.000 Punkte, auch wenn mehr gespeichert sind: Ältere Handgeräte kürzen
 * längere Tracks beim Einlesen von sich aus, und zwar am Ende. Was darunter bleibt, wird
 * Punkt für Punkt geschrieben und nicht noch einmal ausgedünnt.
 *
 * Bewusst von Hand und nicht über phpGPX: Dessen Schreiber gibt Koordinaten als
 * PHP-Zahl aus, nahe am Nullmeridian also in Exponentenschreibweise („5.0E-5“), und
 * das ist in GPX nicht erlaubt.
 */
class PlannedRouteGpxWriter
{
    public const int MAX_POINTS = 10_000;
    public const string CREATOR = 'criticalmass.in';

    private const string NAMESPACE = 'http://www.topografix.com/GPX/1/1';
    private const string DEFAULT_NAME = 'Route';

    public function write(PlannedRoute $route): string
    {
        return $this->writePoints($route->getTitle(), RouteGeometry::decode($route->getPolyline(), $route->getElevations()));
    }

    /**
     * @param list<RoutePoint> $points
     */
    public function writePoints(string $name, array $points): string
    {
        // Vor dem Ausdünnen, damit die Abstände stimmen.
        $points = RouteGeometry::fillElevationGaps($points);

        if (count($points) > self::MAX_POINTS) {
            $points = RoutePointReducer::fit($points, self::MAX_POINTS);
        }

        $name = self::xmlText($name);

        $document = new \DOMDocument('1.0', 'UTF-8');
        $document->formatOutput = true;

        $gpx = $document->createElementNS(self::NAMESPACE, 'gpx');
        $gpx->setAttribute('version', '1.1');
        $gpx->setAttribute('creator', self::CREATOR);
        $gpx->setAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'xsi:schemaLocation', self::NAMESPACE . ' ' . self::NAMESPACE . '/gpx.xsd');
        $document->appendChild($gpx);

        $metadata = $gpx->appendChild($document->createElementNS(self::NAMESPACE, 'metadata'));
        $metadata->appendChild($document->createElementNS(self::NAMESPACE, 'name'))->appendChild($document->createTextNode($name));

        $track = $gpx->appendChild($document->createElementNS(self::NAMESPACE, 'trk'));
        $track->appendChild($document->createElementNS(self::NAMESPACE, 'name'))->appendChild($document->createTextNode($name));
        $segment = $track->appendChild($document->createElementNS(self::NAMESPACE, 'trkseg'));

        foreach ($points as $point) {
            $node = $document->createElementNS(self::NAMESPACE, 'trkpt');
            $node->setAttribute('lat', sprintf('%.6F', $point->latitude));
            $node->setAttribute('lon', sprintf('%.6F', $point->longitude));

            if (null !== $point->elevation) {
                $node->appendChild($document->createElementNS(self::NAMESPACE, 'ele', sprintf('%.1F', $point->elevation)));
            }

            $segment->appendChild($node);
        }

        return (string) $document->saveXML();
    }

    /**
     * Nur Zeichen, die XML 1.0 erlaubt; bleibt nichts, heißt die Route „Route“.
     */
    private static function xmlText(string $text): string
    {
        $text = trim((string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]+/u', '', mb_scrub($text, 'UTF-8')));

        return '' !== $text ? $text : self::DEFAULT_NAME;
    }
}
