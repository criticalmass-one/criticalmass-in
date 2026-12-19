<?php declare(strict_types=1);

namespace App\Criticalmass\Geo\TrackFile;

/**
 * Eine hochgeladene Track-Datei, umgewandelt in GPX.
 */
final readonly class NormalizedTrackFile
{
    public function __construct(
        /** Ursprüngliches Format: gpx, fit oder tcx */
        public string $format,
        public bool $compressed,
        public string $gpxXml,
    ) {
    }

    /**
     * Reine GPX-Dateien müssen nicht umgeschrieben werden, alles andere schon.
     */
    public function isConverted(): bool
    {
        return 'gpx' !== $this->format || $this->compressed;
    }
}
