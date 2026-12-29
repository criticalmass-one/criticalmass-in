<?php declare(strict_types=1);

namespace App\Criticalmass\MassTrackImport\FileTrackImporter;

use App\Entity\Track;
use App\Entity\TrackImportCandidate;

interface FileTrackImporterInterface
{
    /**
     * Turns a confirmed, ride-assigned upload candidate into a real Track and
     * removes the candidate (and its stored file). All or nothing: after a failure the
     * candidate and its file are unchanged and the import can be repeated.
     *
     * A failure resets the entity manager. Entities loaded before are detached then;
     * callers that go on have to load them again.
     *
     * @throws TrackCandidateConsumedException if another request already consumed the candidate
     * @throws \RuntimeException               if the candidate has no ride, its file is missing or a step fails
     */
    public function importCandidate(TrackImportCandidate $candidate): Track;
}
