<?php declare(strict_types=1);

namespace App\Criticalmass\Activity;

use App\Criticalmass\Geo\GpxService\TrackPointSensors;
use phpGPX\Models\GpxFile;
use phpGPX\Models\Point;
use phpGPX\phpGPX;

/**
 * Liest GPX-XML und liefert die Punkte aller Tracks und Segmente der Zeit nach —
 * Geräte teilen pausierte Aufzeichnungen auf mehrere Segmente auf.
 */
class GpxPointReader
{
    public function parse(string $gpxXml): GpxFile
    {
        // phpGPX liest mit simplexml und meldet kaputtes XML sonst als PHP-Warnung je Zeile.
        $previous = libxml_use_internal_errors(true);

        try {
            $gpxFile = (new phpGPX())->parse($gpxXml);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        TrackPointSensors::normalize($gpxFile);

        return $gpxFile;
    }

    /**
     * @return list<Point>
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

                    $points[] = $point;
                }
            }
        }

        usort($points, static fn (Point $a, Point $b): int => $a->time <=> $b->time);

        return $points;
    }
}
