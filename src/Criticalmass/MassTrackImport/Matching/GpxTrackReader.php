<?php declare(strict_types=1);

namespace App\Criticalmass\MassTrackImport\Matching;

use phpGPX\Models\GpxFile;

/**
 * Liest aus einer GPX-Datei, was die Zuordnung braucht: alle Punkte mit Zeit und Lage
 * aus allen Tracks und Segmenten, der Zeit nach sortiert, dazu Name und Sportart.
 *
 * Mehrere `<trk>` oder `<trkseg>` entstehen etwa, wenn ein Gerät die Aufzeichnung
 * pausiert; früher zählte nur der erste Track.
 */
class GpxTrackReader
{
    /**
     * @return list<TrackPoint>
     */
    public function points(GpxFile $gpxFile): array
    {
        $points = [];

        foreach ($gpxFile->tracks as $track) {
            foreach ($track->segments as $segment) {
                foreach ($segment->points as $point) {
                    if (null === $point->latitude || null === $point->longitude || !$point->time instanceof \DateTimeInterface) {
                        continue;
                    }

                    $points[] = new TrackPoint((float) $point->latitude, (float) $point->longitude, $point->time->getTimestamp());
                }
            }
        }

        usort($points, static fn (TrackPoint $a, TrackPoint $b): int => $a->timestamp <=> $b->timestamp);

        return $points;
    }

    public function name(GpxFile $gpxFile): ?string
    {
        foreach ([$gpxFile->tracks[0]->name ?? null, $gpxFile->metadata->name ?? null] as $name) {
            if (is_string($name) && '' !== trim($name)) {
                return trim($name);
            }
        }

        return null;
    }

    public function sport(GpxFile $gpxFile): ?string
    {
        $type = $gpxFile->tracks[0]->type ?? null;

        return is_string($type) && '' !== trim($type) ? trim($type) : null;
    }
}
