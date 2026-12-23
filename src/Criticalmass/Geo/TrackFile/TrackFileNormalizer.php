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

        $format = self::detectFormat($originalName);
        $compressed = TrackFileFormat::isCompressed($originalName);

        $gpxXml = $this->withReadableFile($filePath, $originalName, fn (string $readPath): string => match ($format) {
            'fit' => $this->fitToGpxConverter->convertFileToXmlString($readPath),
            'tcx' => (string) $this->tcxToGpxConverter->convertStringToGpxFile($this->readContent($readPath, 'tcx'))->toXML()->saveXML(),
            default => $this->readContent($readPath, 'gpx'),
        });

        $result = new NormalizedTrackFile($format, $compressed, $gpxXml);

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
        $format = self::detectFormat($originalName);

        return $this->withReadableFile($filePath, $originalName, fn (string $readPath): GpxFile => match ($format) {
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
        $format = self::detectFormat($originalName);

        return $this->withReadableFile($filePath, $originalName, fn (string $readPath): GpxFile => match ($format) {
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
     * Prüft das XML, bevor ein Parser es anfasst: keine DTD, nicht mehr Knoten, Punkte und
     * Track-Container als TrackFileLimits erlaubt. Gezählt wird mit substr_count() und
     * Mustern ohne Treffer-Array — konstanter Speicher, ein paar Durchläufe über den Text.
     *
     * @throws \RuntimeException wenn eine Grenze überschritten ist
     */
    public static function assertXmlLimits(string $xml, string $format): void
    {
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
     * Prüft die Größe, entpackt bei Bedarf (mit Grenze je Format) und räumt danach auf.
     *
     * @template T
     *
     * @param callable(string): T $reader
     *
     * @return T
     */
    private function withReadableFile(string $filePath, string $originalName, callable $reader): mixed
    {
        $format = self::detectFormat($originalName);
        $compressed = TrackFileFormat::isCompressed($originalName);

        $this->assertFileSize($filePath, $originalName);

        $readPath = $compressed ? TrackFileFormat::decompress($filePath, TrackFileLimits::maxContentBytes($format)) : $filePath;

        try {
            return $reader($readPath);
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

        $limit = TrackFileFormat::isCompressed($originalName)
            ? TrackFileLimits::MAX_UPLOAD_BYTES
            : min(TrackFileLimits::MAX_UPLOAD_BYTES, TrackFileLimits::maxContentBytes(self::detectFormat($originalName)));

        if ($size > $limit) {
            throw new \RuntimeException(TrackFileLimits::tooLargeMessage($limit));
        }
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
