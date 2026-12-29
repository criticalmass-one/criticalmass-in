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
     * Bis zu dieser Wegstrecke zwischen zwei bekannten Höhen gilt eine Lücke als Stützpunkt
     * (doppelte Fangweite des Routing-Dienstes) und wird bei der Ausgabe überbrückt. Dasselbe
     * Maß steht in assets/lib/route_profile.js (MAX_HEIGHT_GAP_METERS).
     */
    public const float MAX_ELEVATION_GAP_METERS = 500.0;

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
     * Bewusst mit den gespeicherten Werten und nie mit denen aus `fillElevationGaps()`:
     * Fehlende Höhen überspringt die Summe schon. Ein eingefügter Zwischenwert kann die
     * Schwelle dagegen früher auslösen und die Summe verschieben — der gespeicherte Anstieg
     * einer Route änderte sich dann beim nächsten Speichern ohne Änderung am Verlauf.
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
     * Füllt kurze Lücken in den Höhen für die Ausgabe (GPX, Höhenprofil) — nie für den
     * gespeicherten Stand und nie für den Anstieg. Ein Stützpunkt, den der Routing-Dienst
     * aufs Wegenetz gezogen hat, steht ohne Höhe neben dem gerechneten Verlauf.
     *
     * Eine Folge von Punkten ohne Höhe wird nur als Ganzes gefüllt: zwischen zwei bekannten
     * Höhen linear nach Wegstrecke, wenn der Weg von der einen zur anderen höchstens
     * `$maxGapMeters` lang ist; am Anfang und Ende der Route mit dem Wert des Nachbarn, wenn
     * der Weg vom Rand bis zu ihm so kurz ist. Längere Lücken (gerade gezeichnete oder
     * importierte Strecken ohne Höhen) bleiben leer. Ohne Lücke oder ohne jede bekannte
     * Höhe kommt dieselbe Liste zurück.
     *
     * @param list<RoutePoint> $points
     *
     * @return list<RoutePoint>
     */
    public static function fillElevationGaps(array $points, float $maxGapMeters = self::MAX_ELEVATION_GAP_METERS): array
    {
        $count = count($points);
        $filled = $points;
        $changed = false;
        // Wegstrecke bis zum jeweiligen Punkt, gerechnet erst ab der ersten Lücke.
        $meters = null;
        $index = 0;

        while ($index < $count) {
            if (null !== $points[$index]->elevation) {
                ++$index;

                continue;
            }

            $first = $index;

            while ($index < $count && null === $points[$index]->elevation) {
                ++$index;
            }

            // Die Folge reicht von $first bis $index - 1; davor und dahinter liegt, wenn es sie gibt, eine bekannte Höhe.
            $before = $first > 0 ? $first - 1 : null;
            $after = $index < $count ? $index : null;

            if (null === $before && null === $after) {
                return $points;
            }

            if (null === $meters) {
                $meters = [0.0];

                for ($i = 1; $i < $count; ++$i) {
                    $meters[] = $meters[$i - 1] + self::meters($points[$i - 1], $points[$i]);
                }
            }

            $span = $meters[$after ?? $count - 1] - $meters[$before ?? 0];

            if ($span > $maxGapMeters) {
                continue;
            }

            for ($i = $first; $i < $index; ++$i) {
                if (null === $before) {
                    $elevation = $points[$after]->elevation;
                } elseif (null === $after || $span <= 0.0) {
                    $elevation = $points[$before]->elevation;
                } else {
                    $elevation = $points[$before]->elevation
                        + ($points[$after]->elevation - $points[$before]->elevation) * ($meters[$i] - $meters[$before]) / $span;
                }

                $filled[$i] = new RoutePoint($points[$i]->latitude, $points[$i]->longitude, round((float) $elevation, 1));
                $changed = true;
            }
        }

        return $changed ? $filled : $points;
    }

    /**
     * Das Höhenprofil als Messreihe über die Strecke, in der Form, die auch die Auswertung
     * einer Aufzeichnung liefert (`TrackAnalysis::$series`): Kilometer und mittlere Höhe je
     * Stück der Strecke. Die Einteilung ist dieselbe (`DistanceSeries`), und so zeichnet es
     * derselbe Controller (`track-analysis`).
     *
     * Null, wenn weniger als zwei Punkte eine Höhe haben. Kurze Lücken (Stützpunkte neben
     * dem gerechneten Verlauf) sind gefüllt, siehe `fillElevationGaps()`; längere Stücke ohne
     * Höhe (gerade gezeichnete Abschnitte) bleiben leer, die Kurve überbrückt sie.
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

        $points = self::fillElevationGaps($points);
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
     * Die Grenzen eines Verlaufs als [[Süd, West], [Nord, Ost]], auf drei Stellen nach außen
     * gerundet (rund 100 m): genug für einen Kartenausschnitt, zu grob für einen Ort. Null ohne Punkte.
     *
     * @param list<RoutePoint> $points
     *
     * @return array{array{float, float}, array{float, float}}|null
     */
    public static function bounds(array $points): ?array
    {
        if ([] === $points) {
            return null;
        }

        $latitudes = array_map(static fn (RoutePoint $point): float => $point->latitude, $points);
        $longitudes = array_map(static fn (RoutePoint $point): float => $point->longitude, $points);

        // Erst auf sechs Stellen: 53,25 liegt als Gleitkommazahl knapp daneben und rutschte sonst um eine Stufe.
        $down = static fn (float $degrees): float => floor(round($degrees * 1000, 3)) / 1000;
        $up = static fn (float $degrees): float => ceil(round($degrees * 1000, 3)) / 1000;

        return [
            [$down(min($latitudes)), $down(min($longitudes))],
            [$up(max($latitudes)), $up(max($longitudes))],
        ];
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
