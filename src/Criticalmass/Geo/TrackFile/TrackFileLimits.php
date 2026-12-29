<?php declare(strict_types=1);

namespace App\Criticalmass\Geo\TrackFile;

/**
 * Obergrenzen für hochgeladene Track-Dateien.
 *
 * Sie gelten für jeden Upload-Weg (Tourseite, Sammel-Upload) und werden geprüft, bevor
 * eine Datei geparst wird — beim Entpacken, über die Dateigröße und über eine schnelle
 * Zählung der Punkte. Die Werte liegen weit über dem, was ein echtes Gerät schreibt:
 * Eine 24-Stunden-Aufzeichnung im Sekundentakt hat 86.400 Punkte, als FIT etwa 3 MB.
 */
final class TrackFileLimits
{
    /** So groß darf eine hochgeladene Datei sein, gepackt oder nicht — wie `Track::$trackFile`. */
    public const int MAX_UPLOAD_BYTES = 20 * 1024 * 1024;

    /** Entpackt bzw. ungepackt, je Format. FIT ist binär und braucht je Punkt nur etwa 30 Byte. */
    private const array MAX_CONTENT_BYTES = [
        'fit' => 10 * 1024 * 1024,
        'gpx' => 20 * 1024 * 1024,
        'tcx' => 20 * 1024 * 1024,
    ];

    /** Höchstens so viele Trackpunkte (bzw. FIT-Records) je Datei. */
    public const int MAX_POINTS = 200_000;

    /**
     * Höchstens so viele XML-Knoten (Elemente, Kommentare, Attribute) je GPX/TCX-Datei.
     *
     * Die Punktgrenze allein reicht nicht: 3 Mio. leere `<trk/>` sind 18 MB, phpGPX braucht
     * dafür 1,8 GB, und DOM/SimpleXML belegen ihren Speicher in libxml, an memory_limit
     * vorbei. Ein echtes GPX mit Höhe und Zeit hat fünf Knoten je Punkt (trkpt, lat, lon,
     * ele, time), mit Garmin-Erweiterungen etwa zehn bei rund 300 Byte — in 20 MB passen so
     * höchstens rund 1 Mio. Knoten.
     */
    public const int MAX_XML_NODES = 1_250_000;

    /** Höchstens so viele `<trk>` und `<rte>` zusammen; phpGPX legt je eines ein Objekt samt Statistik an. */
    public const int MAX_GPX_TRACKS = 1_000;

    /** Höchstens so viele `<trkseg>`; manche Geräte beginnen nach jeder Pause ein neues. */
    public const int MAX_GPX_SEGMENTS = 20_000;

    /** Höchstens so viele `<link>`; Geräte schreiben einen in die Metadaten, nicht je Punkt. */
    public const int MAX_GPX_LINKS = 1_000;

    public static function maxContentBytes(string $format): int
    {
        return self::MAX_CONTENT_BYTES[$format] ?? self::MAX_CONTENT_BYTES['gpx'];
    }

    public static function tooLargeMessage(int $limitBytes): string
    {
        return sprintf('Die Datei ist zu groß — erlaubt sind höchstens %d MB.', intdiv($limitBytes, 1024 * 1024));
    }

    public static function tooComplexMessage(): string
    {
        return 'Die Datei ist zu verschachtelt — sie enthält zu viele Elemente für einen Track.';
    }

    public static function tooManyPointsMessage(): string
    {
        return sprintf('Die Datei enthält zu viele Punkte — erlaubt sind höchstens %s.', number_format(self::MAX_POINTS, 0, ',', '.'));
    }
}
