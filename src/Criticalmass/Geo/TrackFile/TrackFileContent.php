<?php declare(strict_types=1);

namespace App\Criticalmass\Geo\TrackFile;

/**
 * Erkennt das Format einer Track-Datei an ihren ersten Bytes statt am Namen (#1395).
 *
 * finfo hilft hier nicht: Eine FIT-Datei ist dort `application/octet-stream` wie jede
 * andere Binärdatei, und ein GPX ohne XML-Deklaration gilt als `text/plain` oder, je nach
 * Beschreibungstext, als `text/html`.
 *
 * Ohne Treffer entscheidet der Aufrufer nach dem Namen; die Prüfungen des jeweiligen
 * Formats (FitReader, TrackFileNormalizer::assertXmlLimits) laufen in jedem Fall.
 */
final class TrackFileContent
{
    /** So weit wird nach dem Wurzelelement gesucht; davor stehen höchstens Deklaration und Kommentare. */
    private const int SNIFF_BYTES = 64 * 1024;

    private const string PADDING = " \n\r\t\v";

    private const string BYTE_ORDER_MARK = "\xEF\xBB\xBF";

    /**
     * @return 'gpx'|'fit'|'tcx'|null
     */
    public static function detectFormat(string $filePath): ?string
    {
        $head = self::head($filePath, self::SNIFF_BYTES);

        if ('.FIT' === substr($head, 8, 4) && in_array(ord($head[0]), [12, 14], true)) {
            return 'fit';
        }

        return match (self::rootElement($head)) {
            'gpx' => 'gpx',
            'TrainingCenterDatabase' => 'tcx',
            default => null,
        };
    }

    public static function isGzip(string $filePath): bool
    {
        return "\x1F\x8B" === self::head($filePath, 2);
    }

    /** Name des ersten Elements ohne Präfix; Deklaration, Anweisungen und Kommentare davor zählen nicht. */
    private static function rootElement(string $head): ?string
    {
        $position = strspn($head, self::PADDING);

        if (0 === substr_compare($head, self::BYTE_ORDER_MARK, min($position, strlen($head)), 3)) {
            $position += 3;
        }

        while (true) {
            $position += strspn($head, self::PADDING, $position);

            $terminator = match (true) {
                '<?' === substr($head, $position, 2) => '?>',
                '<!--' === substr($head, $position, 4) => '-->',
                default => null,
            };

            if (null === $terminator) {
                break;
            }

            $end = strpos($head, $terminator, $position);

            if (false === $end) {
                return null;
            }

            $position = $end + strlen($terminator);
        }

        return 1 === preg_match('~\G<(?:[A-Za-z_][\w.-]*:)?([A-Za-z]+)[\s/>]~', $head, $matches, 0, $position) ? $matches[1] : null;
    }

    private static function head(string $filePath, int $length): string
    {
        $head = @file_get_contents($filePath, false, null, 0, $length);

        return false === $head ? '' : $head;
    }
}
