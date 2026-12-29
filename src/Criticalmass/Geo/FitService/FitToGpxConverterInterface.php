<?php declare(strict_types=1);

namespace App\Criticalmass\Geo\FitService;

use App\Criticalmass\Geo\TrackFile\NoGpsPointsException;
use phpGPX\Models\GpxFile;

interface FitToGpxConverterInterface
{
    /**
     * Parses a Garmin FIT file and converts its GPS track records into an in-memory
     * phpGPX representation (the same model the application already uses for GPX).
     *
     * @throws NoGpsPointsException if the file contains no GPS track points
     * @throws \RuntimeException if the file cannot be parsed
     */
    public function convertFileToGpxFile(string $fitFilePath): GpxFile;

    /**
     * Alle Messpunkte ohne Lage, für Aufzeichnungen ohne GPS. Nur im Speicher zu
     * gebrauchen: Als GPX geschrieben wäre das Ergebnis ungültig.
     *
     * @throws \RuntimeException if the file cannot be parsed or contains no records
     */
    public function convertFileToSensorFile(string $fitFilePath): GpxFile;

    /**
     * Convenience wrapper returning the serialised GPX XML for the given FIT file.
     *
     * @throws \RuntimeException if the file cannot be parsed or contains no GPS track points
     */
    public function convertFileToXmlString(string $fitFilePath): string;
}
