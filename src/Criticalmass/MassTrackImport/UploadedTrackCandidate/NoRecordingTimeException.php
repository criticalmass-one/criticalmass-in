<?php declare(strict_types=1);

namespace App\Criticalmass\MassTrackImport\UploadedTrackCandidate;

/**
 * Die Datei trägt keine echte Aufzeichnungszeit (gezeichnete oder ohne Zeit exportierte
 * Strecke). Eigener Typ, damit der Upload auf der Tourseite einen eigenen Text zeigen kann.
 */
class NoRecordingTimeException extends \RuntimeException
{
}
