<?php declare(strict_types=1);

namespace App\Criticalmass\Geo\TrackFile;

use App\Criticalmass\Geo\FitService\FitToGpxConverterInterface;
use App\Criticalmass\Geo\TcxService\TcxToGpxConverter;
use App\Criticalmass\MassTrackImport\UploadedTrackCandidate\TrackFileFormat;

/**
 * Wandelt eine hochgeladene Track-Datei (GPX, FIT, TCX, jeweils auch als .gz) in GPX-XML.
 *
 * Dateien ohne erkennbare Endung gelten als GPX — so verhielt sich der Einzel-Upload
 * schon immer; ob es wirklich GPX ist, prüft danach die GPX-Validierung.
 */
class TrackFileNormalizer
{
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
     * @throws \RuntimeException wenn die Datei nicht entpackt oder umgewandelt werden kann
     */
    public function normalize(string $filePath, string $originalName): NormalizedTrackFile
    {
        $format = self::detectFormat($originalName);
        $compressed = TrackFileFormat::isCompressed($originalName);

        $readPath = $compressed ? TrackFileFormat::decompress($filePath) : $filePath;

        try {
            $gpxXml = match ($format) {
                'fit' => $this->fitToGpxConverter->convertFileToXmlString($readPath),
                'tcx' => (string) $this->tcxToGpxConverter->convertFileToGpxFile($readPath)->toXML()->saveXML(),
                default => $this->readFile($readPath),
            };
        } catch (\RuntimeException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            // Der FIT-Parser wirft bei kaputten Dateien beliebige Fehler.
            throw new \RuntimeException($exception->getMessage(), 0, $exception);
        } finally {
            if ($readPath !== $filePath) {
                @unlink($readPath);
            }
        }

        return new NormalizedTrackFile($format, $compressed, $gpxXml);
    }

    private function readFile(string $path): string
    {
        $content = @file_get_contents($path);

        if (false === $content) {
            throw new \RuntimeException('Die Datei konnte nicht gelesen werden.');
        }

        return $content;
    }
}
