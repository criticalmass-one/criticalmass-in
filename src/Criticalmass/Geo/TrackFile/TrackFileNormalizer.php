<?php declare(strict_types=1);

namespace App\Criticalmass\Geo\TrackFile;

use App\Criticalmass\Geo\FitService\FitToGpxConverterInterface;
use App\Criticalmass\Geo\TcxService\TcxToGpxConverter;
use App\Criticalmass\MassTrackImport\UploadedTrackCandidate\TrackFileFormat;
use phpGPX\Models\GpxFile;
use phpGPX\phpGPX;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Wandelt eine hochgeladene Track-Datei (GPX, FIT, TCX, jeweils auch als .gz) in GPX.
 *
 * Der einzige Weg, auf dem hochgeladene Track-Dateien gelesen werden — vom Einzel-Upload
 * auf der Tourseite (Validator und Controller) wie vom Sammel-Upload
 * (UploadedTrackCandidateFactory). Deshalb liegen hier auch die Grenzen aus
 * TrackFileLimits: Dateigröße, entpackte Größe je Format, Zahl der Punkte und der
 * XML-Knoten. Geprüft
 * wird jeweils, bevor der eigentliche Parser läuft.
 *
 * Dateien ohne erkennbare Endung gelten als GPX — so verhielt sich der Einzel-Upload
 * schon immer; ob es wirklich GPX ist, prüft danach die GPX-Validierung.
 */
class TrackFileNormalizer implements ResetInterface
{
    public const string UNSUPPORTED_ENCODING_MESSAGE = 'Die Datei ist nicht als UTF-8 gespeichert oder enthält Binärdaten.';

    /**
     * Erlaubte Angaben in der XML-Deklaration. In all diesen Kodierungen stehen die
     * ASCII-Zeichen als dieselben einzelnen Bytes wie in UTF-8 — nur dann sehen die
     * Prüfungen auf den Rohbytes dasselbe „<“, „=“ und „<!DOCTYPE“ wie der Parser.
     */
    private const array XML_ENCODINGS = ['UTF-8', 'UTF8', 'US-ASCII', 'ASCII', 'ISO-8859-1', 'ISO-8859-15', 'WINDOWS-1252'];

    /** Leerraum nach der XML-Spezifikation: Tab, Zeilenvorschub, Wagenrücklauf, Leerzeichen. */
    private const string XML_SPACE = '\x09\x0A\x0D\x20';

    /** GPX-Punkte: Trackpunkte, Routenpunkte und Wegpunkte, auch mit Präfix. */
    private const string GPX_POINT_PATTERN = '/<(?:[A-Za-z_][\w.-]*:)?(?:trkpt|rtept|wpt)[\s>\/]/';

    private const string TCX_POINT_PATTERN = '/<(?:[A-Za-z_][\w.-]*:)?Trackpoint[\s>\/]/';

    /** GPX-Elemente, aus denen phpGPX eigene Objekte baut, je mit ihrer Obergrenze. */
    private const array GPX_CONTAINER_PATTERNS = [
        '/<(?:[A-Za-z_][\w.-]*:)?(?:trk|rte)[\s>\/]/' => TrackFileLimits::MAX_GPX_TRACKS,
        '/<(?:[A-Za-z_][\w.-]*:)?trkseg[\s>\/]/' => TrackFileLimits::MAX_GPX_SEGMENTS,
        '/<(?:[A-Za-z_][\w.-]*:)?link[\s>\/]/' => TrackFileLimits::MAX_GPX_LINKS,
    ];

    /**
     * Ergebnis des letzten normalize()-Aufrufs. Auf der Tourseite liest erst der Validator
     * die Datei, dann der Controller — umgewandelt wird sie trotzdem nur einmal.
     *
     * @var array{key: string, result: NormalizedTrackFile}|null
     */
    private ?array $lastNormalized = null;

    public function __construct(
        private readonly FitToGpxConverterInterface $fitToGpxConverter,
        private readonly TcxToGpxConverter $tcxToGpxConverter,
    ) {
    }

    public static function detectFormat(string $originalName): string
    {
        return TrackFileFormat::detect($originalName) ?? 'gpx';
    }

    /**
     * GPX-XML zur Datei; eine ungepackte GPX-Datei kommt unverändert zurück.
     *
     * @throws \RuntimeException wenn die Datei zu groß ist, zu viele Punkte hat oder nicht umgewandelt werden kann
     */
    public function normalize(string $filePath, string $originalName): NormalizedTrackFile
    {
        $this->assertFileSize($filePath, $originalName);
        $key = $this->cacheKey($filePath, $originalName);

        if (null !== $key && $key === ($this->lastNormalized['key'] ?? null)) {
            return $this->lastNormalized['result'];
        }

        $compressed = self::isCompressed($filePath, $originalName);

        $result = $this->withReadableFile($filePath, $originalName, fn (string $readPath, string $format): NormalizedTrackFile => new NormalizedTrackFile($format, $compressed, match ($format) {
            'fit' => $this->fitToGpxConverter->convertFileToXmlString($readPath),
            'tcx' => (string) $this->tcxToGpxConverter->convertStringToGpxFile($this->readContent($readPath, 'tcx'))->toXML()->saveXML(),
            default => $this->readContent($readPath, 'gpx'),
        }));

        if (null !== $key) {
            $this->lastNormalized = ['key' => $key, 'result' => $result];
        }

        return $result;
    }

    /**
     * Die Datei als phpGPX-Modell, für die Zuordnung im Sammel-Upload.
     *
     * @throws \RuntimeException wenn die Datei zu groß ist, zu viele Punkte hat oder nicht gelesen werden kann
     */
    public function loadGpxFile(string $filePath, string $originalName): GpxFile
    {
        return $this->withReadableFile($filePath, $originalName, fn (string $readPath, string $format): GpxFile => match ($format) {
            'fit' => $this->fitToGpxConverter->convertFileToGpxFile($readPath),
            'tcx' => $this->tcxToGpxConverter->convertStringToGpxFile($this->readContent($readPath, 'tcx')),
            default => phpGPX::parse($this->readContent($readPath, 'gpx')),
        });
    }

    /**
     * Die Messpunkte einer FIT- oder TCX-Datei ohne Lage, mit denselben Grenzen. Nur für
     * private Aktivitäten — ein Track braucht Koordinaten und geht über normalize().
     *
     * @throws \RuntimeException wenn die Datei zu groß ist, zu viele Punkte hat oder nicht gelesen werden kann
     */
    public function loadSensorFile(string $filePath, string $originalName): GpxFile
    {
        return $this->withReadableFile($filePath, $originalName, fn (string $readPath, string $format): GpxFile => match ($format) {
            'fit' => $this->fitToGpxConverter->convertFileToSensorFile($readPath),
            'tcx' => $this->tcxToGpxConverter->convertStringToSensorFile($this->readContent($readPath, 'tcx')),
            default => throw new NoGpsPointsException('Eine GPX-Datei ohne Lage enthält keine Messwerte.'),
        });
    }

    public function reset(): void
    {
        $this->lastNormalized = null;
    }

    /**
     * Prüft das XML, bevor ein Parser es anfasst: eine Kodierung, in der die Rohbytes
     * lesbar sind, keine DTD, nicht mehr Knoten, Punkte und Track-Container als
     * TrackFileLimits erlaubt. Gezählt wird mit substr_count() und Mustern ohne
     * Treffer-Array — konstanter Speicher, ein paar Durchläufe über den Text.
     *
     * @throws \RuntimeException wenn die Kodierung nicht erlaubt oder eine Grenze überschritten ist
     */
    public static function assertXmlLimits(string $xml, string $format): void
    {
        // Zuerst: Alles Weitere liest Bytes und gilt nur, wenn der Parser dieselben Zeichen sieht.
        self::assertXmlEncoding($xml);

        // GPX und TCX haben keine DTD. Ohne sie gibt es keine Entitäten, die libxml als
        // eigene Knoten anlegt oder aufbläht — und die Knotenzählung unten bleibt vollständig.
        if (false !== stripos($xml, '<!DOCTYPE') || false !== stripos($xml, '<!ENTITY')) {
            throw new \RuntimeException('Die Datei enthält eine DTD — das ist in GPX und TCX nicht vorgesehen.');
        }

        // Jeder Knoten außer Text beginnt mit „<“ (ohne die schließenden Tags „</“), jedes
        // Attribut braucht ein „=“. Textknoten liegen zwischen zwei Tags, es gibt also nicht
        // mehr davon als Tags.
        $nodes = substr_count($xml, '<') - substr_count($xml, '</') + substr_count($xml, '=');

        if ($nodes > TrackFileLimits::MAX_XML_NODES) {
            throw new \RuntimeException(TrackFileLimits::tooComplexMessage());
        }

        $count = preg_match_all('tcx' === $format ? self::TCX_POINT_PATTERN : self::GPX_POINT_PATTERN, $xml);

        if (false === $count || $count > TrackFileLimits::MAX_POINTS) {
            throw new \RuntimeException(TrackFileLimits::tooManyPointsMessage());
        }

        if ('tcx' === $format) {
            return;
        }

        foreach (self::GPX_CONTAINER_PATTERNS as $pattern => $limit) {
            $count = preg_match_all($pattern, $xml);

            if (false === $count || $count > $limit) {
                throw new \RuntimeException(TrackFileLimits::tooComplexMessage());
            }
        }
    }

    /**
     * Lehnt jede Datei ab, die libxml anders liest als die Byte-Prüfungen in assertXmlLimits().
     *
     * libxml erkennt die Kodierung an den ersten Bytes (BOM, UTF-16/UTF-32 ohne BOM,
     * EBCDIC) und an der XML-Deklaration (über iconv auch UTF-7 und vieles mehr). In all
     * diesen Kodierungen steht „<!DOCTYPE“ nicht als diese Bytes in der Datei: Die
     * DTD-Sperre und die Zählung von Knoten und Punkten träfen nichts, der Parser läse
     * die Datei trotzdem.
     *
     * @throws \RuntimeException wenn die Datei nicht UTF-8 oder eine ASCII-verträgliche Kodierung ist
     */
    private static function assertXmlEncoding(string $xml): void
    {
        // UTF-16 und UTF-32 brauchen für jedes ASCII-Zeichen Nullbytes, mit und ohne BOM.
        // Abgelehnt wird jedes Nullbyte, auch am Dateianfang und am Dateiende: Was libxml
        // damit macht, hängt von der Fassung ab (2.9 hört am Ende dort auf zu lesen, 2.14
        // lehnt die Datei ab), und ltrim() im TCX-Konverter entfernt führende Nullbytes.
        if (str_contains($xml, "\x00")) {
            throw new \RuntimeException(self::UNSUPPORTED_ENCODING_MESSAGE);
        }

        // Ein UTF-8-BOM ist erlaubt. Davor oder dahinter wird übersprungen, was der
        // TCX-Konverter vor dem Parsen vom Dateianfang entfernt — geprüft wird, was beim
        // Parser ankommt. Wiederholt, damit keine Folge aus beidem die Deklaration verdeckt.
        $start = 0;

        do {
            $before = $start;
            $start += strspn($xml, TcxToGpxConverter::LEADING_PADDING, $start);

            if (0 === substr_compare($xml, "\xEF\xBB\xBF", $start, 3)) {
                $start += 3;
            }
        } while ($start !== $before);

        // UTF-16-BOM in beiden Richtungen (die UTF-32-BOMs beginnen genauso oder mit einem
        // Nullbyte) und „<?xm“ in EBCDIC, woran libxml diese Kodierung ohne BOM erkennt.
        foreach (["\xFF\xFE", "\xFE\xFF", "\x4C\x6F\xA7\x94"] as $signature) {
            if (0 === substr_compare($xml, $signature, $start, strlen($signature))) {
                throw new \RuntimeException(self::UNSUPPORTED_ENCODING_MESSAGE);
            }
        }

        if (1 !== preg_match('/\G<\?xml[' . self::XML_SPACE . ']/', $xml, $matches, 0, $start)) {
            // Ohne Deklaration liest libxml UTF-8.
            return;
        }

        // Die Deklaration reicht bis zum ersten „>“; fehlt es, ist es die ganze Datei.
        $declaration = substr($xml, $start, strcspn($xml, '>', $start));
        $mentions = substr_count(strtolower($declaration), 'encoding');

        if (0 === $mentions) {
            return;
        }

        $pattern = '/[' . self::XML_SPACE . ']encoding[' . self::XML_SPACE . ']*=[' . self::XML_SPACE . ']*(["\'])([A-Za-z][A-Za-z0-9._-]*)\1/';

        // Im Zweifel ablehnen: mehrere Angaben, eine unlesbare oder eine, die nicht auf der Liste steht.
        if (1 !== $mentions
            || 1 !== preg_match($pattern, $declaration, $matches)
            || !in_array(strtoupper($matches[2]), self::XML_ENCODINGS, true)
        ) {
            throw new \RuntimeException(self::UNSUPPORTED_ENCODING_MESSAGE);
        }
    }

    /**
     * Prüft die Größe, entpackt bei Bedarf (mit Grenze je Format) und räumt danach auf.
     *
     * Das Format, das der Leser bekommt, steht in der Datei (TrackFileContent); nur wenn
     * dort nichts Bekanntes steht, zählt der Name. Vor dem Entpacken gilt der Name.
     *
     * @template T
     *
     * @param callable(string, string): T $reader
     *
     * @return T
     */
    private function withReadableFile(string $filePath, string $originalName, callable $reader): mixed
    {
        $format = self::detectFormat($originalName);
        $compressed = self::isCompressed($filePath, $originalName);

        $this->assertFileSize($filePath, $originalName);

        $readPath = $compressed ? TrackFileFormat::decompress($filePath, TrackFileLimits::maxContentBytes($format)) : $filePath;

        try {
            return $reader($readPath, TrackFileContent::detectFormat($readPath) ?? $format);
        } catch (\RuntimeException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            // phpGPX und die XML-Erweiterungen werfen bei kaputten Dateien beliebige Fehler.
            throw new \RuntimeException($exception->getMessage(), 0, $exception);
        } finally {
            if ($readPath !== $filePath) {
                @unlink($readPath);
            }
        }
    }

    /**
     * Gepackt höchstens MAX_UPLOAD_BYTES, ungepackt zusätzlich höchstens die Grenze des Formats.
     */
    private function assertFileSize(string $filePath, string $originalName): void
    {
        $size = @filesize($filePath);

        if (false === $size) {
            throw new \RuntimeException('Die Datei konnte nicht gelesen werden.');
        }

        $limit = self::isCompressed($filePath, $originalName)
            ? TrackFileLimits::MAX_UPLOAD_BYTES
            : min(TrackFileLimits::MAX_UPLOAD_BYTES, TrackFileLimits::maxContentBytes(self::detectFormat($originalName)));

        if ($size > $limit) {
            throw new \RuntimeException(TrackFileLimits::tooLargeMessage($limit));
        }
    }

    /** Am Namen oder am Inhalt; ein Browser kann `ride.gpx.gz` auch schon entpackt gespeichert haben. */
    private static function isCompressed(string $filePath, string $originalName): bool
    {
        return TrackFileFormat::isCompressed($originalName) || TrackFileContent::isGzip($filePath);
    }

    private function readContent(string $path, string $format): string
    {
        $content = @file_get_contents($path);

        if (false === $content) {
            throw new \RuntimeException('Die Datei konnte nicht gelesen werden.');
        }

        self::assertXmlLimits($content, $format);

        return $content;
    }

    private function cacheKey(string $filePath, string $originalName): ?string
    {
        $hash = @sha1_file($filePath);

        return false === $hash ? null : $hash . '|' . $originalName;
    }
}
