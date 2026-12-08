<?php declare(strict_types=1);

namespace App\Criticalmass\MassTrackImport\ExistingTracks;

use App\Entity\Track;

/**
 * Was ein Nutzer zu einer Tour schon an Tracks hat, getrennt nach Herkunft.
 *
 * Über die Strava-API importierte Tracks dürfen nach Stravas Bedingungen nicht dauerhaft
 * öffentlich bleiben; eine hochgeladene Datei derselben Fahrt ersetzt sie.
 */
final readonly class ExistingTracks
{
    /**
     * @param list<Track> $ownFiles     aus eigenen Dateien
     * @param list<Track> $stravaTracks über die Strava-API importiert
     */
    public function __construct(
        public array $ownFiles,
        public array $stravaTracks,
    ) {
    }

    public function hasOwnFile(): bool
    {
        return [] !== $this->ownFiles;
    }

    public function hasStravaTrack(): bool
    {
        return [] !== $this->stravaTracks;
    }
}
