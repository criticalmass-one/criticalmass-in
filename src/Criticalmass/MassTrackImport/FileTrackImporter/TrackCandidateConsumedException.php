<?php declare(strict_types=1);

namespace App\Criticalmass\MassTrackImport\FileTrackImporter;

/** Den Kandidaten gibt es nicht mehr: Eine andere Anfrage hat ihn übernommen oder verworfen. */
final class TrackCandidateConsumedException extends \RuntimeException
{
}
