<?php declare(strict_types=1);

namespace Tests\Criticalmass\PlannedRoute;

/**
 * Baut GPX-Dateien, wie Planer und Geräte sie schreiben: als Track mit oder ohne Zeit
 * und als reine Route.
 */
final class RouteTestFiles
{
    private const string HEADER = '<?xml version="1.0" encoding="UTF-8"?><gpx version="1.1" creator="test" xmlns="http://www.topografix.com/GPX/1/1">';

    /**
     * Geradeaus nach Norden ab Lüneburg, je Punkt rund 83 m und einen Meter höher.
     */
    public static function track(int $points = 61, bool $time = false, bool $elevation = true, ?string $name = 'Aus der Datei'): string
    {
        return self::HEADER . '<trk>' . self::name($name) . '<trkseg>' . self::points('trkpt', $points, $time, $elevation) . '</trkseg></trk></gpx>';
    }

    /**
     * Eine reine Route, wie Planer sie für die Navigation exportieren.
     */
    public static function route(int $points = 61, ?string $name = null): string
    {
        return self::HEADER . '<rte>' . self::name($name) . self::points('rtept', $points, false, true) . '</rte></gpx>';
    }

    /**
     * Kurze Route mit den Abbiegepunkten und daneben der volle Track.
     */
    public static function routeAndTrack(int $routePoints = 5, int $trackPoints = 61): string
    {
        return self::HEADER
            . '<rte><name>Abbiegepunkte</name>' . self::points('rtept', $routePoints, false, false) . '</rte>'
            . '<trk><name>Voller Verlauf</name><trkseg>' . self::points('trkpt', $trackPoints, false, true) . '</trkseg></trk></gpx>';
    }

    public static function wrap(string $body): string
    {
        return self::HEADER . $body . '</gpx>';
    }

    public static function points(string $tag, int $count, bool $time, bool $elevation, float $latitude = 53.25, float $longitude = 10.41): string
    {
        $xml = '';
        $clock = new \DateTime('2026-05-03 08:00:00', new \DateTimeZone('UTC'));

        for ($i = 0; $i < $count; ++$i) {
            $xml .= sprintf('<%s lat="%.6F" lon="%.6F">', $tag, $latitude + $i * 0.00075, $longitude);

            if ($elevation) {
                $xml .= sprintf('<ele>%d</ele>', 20 + $i);
            }

            if ($time) {
                $xml .= sprintf('<time>%s</time>', $clock->format('Y-m-d\TH:i:s\Z'));
                $clock->modify('+30 seconds');
            }

            $xml .= sprintf('</%s>', $tag);
        }

        return $xml;
    }

    private static function name(?string $name): string
    {
        return null !== $name ? sprintf('<name>%s</name>', htmlspecialchars($name, \ENT_XML1)) : '';
    }
}
