<?php declare(strict_types=1);

namespace App\Criticalmass\PlannedRoute;

use App\Criticalmass\MassTrackImport\Matching\TrackRideMatcher;
use App\Criticalmass\TrackAnalysis\DistanceSeries;
use App\Criticalmass\TrackAnalysis\ElevationGain;

/**
 * Rechnet mit Routenverläufen: Länge, Anstieg und die Übersetzung zwischen Punktliste
 * und dem, was in der Zeile steht (kodierte Polylinie plus Höhenliste).
 */
final class RouteGeometry
{
    /**
     * Luftlinie in Metern — dieselbe Formel wie beim Zuordnen von Tracks.
     */
    public static function meters(RoutePoint $a, RoutePoint $b): float
    {
        return TrackRideMatcher::meters($a->latitude, $a->longitude, $b->latitude, $b->longitude);
    }

    /**
     * @param list<RoutePoint> $points
     */
    public static function distanceKm(array $points): float
    {
        $meters = 0.0;

        for ($index = 1, $count = count($points); $index < $count; ++$index) {
            $meters += self::meters($points[$index - 1], $points[$index]);
        }

        return $meters / 1000;
    }

    /**
     * Summe der Anstiege in Metern; null, wenn kein Punkt eine Höhe hat. Gerechnet wie bei
     * einer Aufzeichnung.
     *
     * @param list<RoutePoint> $points
     */
    public static function elevationGain(array $points): ?float
    {
        return ElevationGain::sum(array_map(static fn (RoutePoint $point): ?float => $point->elevation, $points));
    }

    /**
     * @param list<RoutePoint> $points
     */
    public static function encodePolyline(array $points): string
    {
        return \Polyline::encode(array_map(static fn (RoutePoint $point): array => [$point->latitude, $point->longitude], $points));
    }

    /**
     * Ein Wert je Punkt, oder null, wenn kein Punkt eine Höhe hat.
     *
     * @param list<RoutePoint> $points
     *
     * @return list<float|null>|null
     */
    public static function elevations(array $points): ?array
    {
        $elevations = array_map(static fn (RoutePoint $point): ?float => $point->elevation, $points);

        return [] !== array_filter($elevations, static fn (?float $elevation): bool => null !== $elevation) ? $elevations : null;
    }

    /**
     * Das Höhenprofil als Messreihe über die Strecke, in der Form, die auch die Auswertung
     * einer Aufzeichnung liefert (`TrackAnalysis::$series`): Kilometer und mittlere Höhe je
     * Stück der Strecke. Die Einteilung ist dieselbe (`DistanceSeries`), und so zeichnet es
     * derselbe Controller (`track-analysis`).
     *
     * Null, wenn weniger als zwei Punkte eine Höhe haben. Stücke ohne Höhe (gerade
     * gezeichnete Abschnitte) bleiben leer; die Kurve überbrückt sie.
     *
     * @param list<RoutePoint> $points
     *
     * @return array{distance: list<float>, elevation: list<float|null>}|null
     */
    public static function profileSeries(array $points, int $maxBuckets = DistanceSeries::MAX_BUCKETS): ?array
    {
        $count = count($points);
        $known = count(array_filter($points, static fn (RoutePoint $point): bool => null !== $point->elevation));

        if ($known < 2) {
            return null;
        }

        $meters = [0.0];

        for ($index = 1; $index < $count; ++$index) {
            $meters[] = $meters[$index - 1] + self::meters($points[$index - 1], $points[$index]);
        }

        $buckets = DistanceSeries::buckets($count, $maxBuckets);
        $elevation = DistanceSeries::means($meters, array_map(static fn (RoutePoint $point): ?float => $point->elevation, $points), $buckets);

        if (null === $elevation) {
            return null;
        }

        return ['distance' => DistanceSeries::distances($meters[$count - 1], $buckets), 'elevation' => $elevation];
    }

    /**
     * Liest eine kodierte Polylinie als Paare aus Breite und Länge; null, wenn sie keine
     * ist (fremde Zeichen, abgeschnitten, ungerade Zahl von Werten, Werte jenseits der Erde).
     *
     * Eigener Leser statt `\Polyline::decode()`: Der liest mit `ord(substr(…))` und löst
     * damit seit PHP 8.5 je Zeichen eine Deprecation aus — bei 20.000 Punkten weit über
     * hunderttausend —, und er nimmt jeden Unsinn an.
     *
     * @return list<array{float, float}>|null
     */
    public static function decodeCoordinates(string $polyline): ?array
    {
        $length = strlen($polyline);
        $coordinates = [];
        $latitude = 0;
        $longitude = 0;
        $index = 0;

        while ($index < $length) {
            foreach ([0, 1] as $axis) {
                $result = 0;
                $shift = 0;

                do {
                    // Sechs Zeichen reichen für jede Entfernung auf der Erde.
                    if ($index >= $length || $shift > 25) {
                        return null;
                    }

                    $byte = ord($polyline[$index++]) - 63;

                    if ($byte < 0 || $byte > 63) {
                        return null;
                    }

                    $result |= ($byte & 0x1F) << $shift;
                    $shift += 5;
                } while ($byte >= 0x20);

                $delta = 1 === ($result & 1) ? ~($result >> 1) : $result >> 1;

                if (0 === $axis) {
                    $latitude += $delta;
                } else {
                    $longitude += $delta;
                }
            }

            if (abs($latitude) > 9_000_000 || abs($longitude) > 18_000_000) {
                return null;
            }

            // (float): PHP teilt zwei ganze Zahlen ohne Rest zu einer ganzen Zahl.
            $coordinates[] = [(float) ($latitude / 100_000), (float) ($longitude / 100_000)];
        }

        return $coordinates;
    }

    /**
     * Passt die Höhenliste nicht zur Polylinie, gilt die Route als ohne Höhen — lieber
     * keine als die falsche am falschen Punkt.
     *
     * @param array<mixed>|null $elevations
     *
     * @return list<RoutePoint>
     */
    public static function decode(string $polyline, ?array $elevations = null): array
    {
        $pairs = self::decodeCoordinates($polyline) ?? [];
        $elevations = null !== $elevations && count($elevations) === count($pairs) ? array_values($elevations) : null;
        $points = [];

        foreach ($pairs as $index => $pair) {
            $elevation = $elevations[$index] ?? null;
            $points[] = new RoutePoint((float) $pair[0], (float) $pair[1], is_numeric($elevation) ? (float) $elevation : null);
        }

        return $points;
    }
}
