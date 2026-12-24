<?php declare(strict_types=1);

namespace Tests\Criticalmass\Geo\TcxService;

use App\Criticalmass\Geo\TcxService\TcxToGpxConverter;
use App\Criticalmass\MassTrackImport\Matching\GpxTrackReader;
use App\Criticalmass\MassTrackImport\UploadedTrackCandidate\TrackFileFormat;
use PHPUnit\Framework\TestCase;

class TcxToGpxConverterTest extends TestCase
{
    // Strava-Export: Leerzeichen vor der Deklaration, ein Punkt ohne Position.
    private const string TCX = <<<'XML'
          <?xml version="1.0" encoding="UTF-8"?>
        <TrainingCenterDatabase xmlns="http://www.garmin.com/xmlschemas/TrainingCenterDatabase/v2">
          <Activities>
            <Activity Sport="Biking">
              <Id>2026-11-27T17:30:00Z</Id>
              <Lap StartTime="2026-11-27T17:30:00Z"><Track>
                <Trackpoint><Time>2026-11-27T17:30:00Z</Time><Position><LatitudeDegrees>53.5918</LatitudeDegrees><LongitudeDegrees>10.0089</LongitudeDegrees></Position><AltitudeMeters>12.5</AltitudeMeters></Trackpoint>
                <Trackpoint><Time>2026-11-27T17:30:10Z</Time></Trackpoint>
                <Trackpoint><Time>2026-11-27T18:30:20.000+01:00</Time><Position><LatitudeDegrees>53.5920</LatitudeDegrees><LongitudeDegrees>10.0095</LongitudeDegrees></Position></Trackpoint>
              </Track></Lap>
              <Notes>Critical Mass</Notes>
            </Activity>
          </Activities>
        </TrainingCenterDatabase>
        XML;

    public function testConvertsTrackpointsSportAndName(): void
    {
        $gpxFile = (new TcxToGpxConverter())->convertStringToGpxFile(self::TCX);
        $reader = new GpxTrackReader();
        $points = $reader->points($gpxFile);

        self::assertCount(2, $points);
        self::assertSame(53.5918, $points[0]->latitude);
        self::assertSame(1795800600, $points[0]->timestamp);
        self::assertSame(1795800620, $points[1]->timestamp);
        self::assertSame('Biking', $reader->sport($gpxFile));
        self::assertSame('Critical Mass', $reader->name($gpxFile));
    }

    public function testRejectsAFileWithoutPositions(): void
    {
        $this->expectException(\App\Criticalmass\Geo\TrackFile\NoGpsPointsException::class);

        (new TcxToGpxConverter())->convertStringToGpxFile('<TrainingCenterDatabase xmlns="http://www.garmin.com/xmlschemas/TrainingCenterDatabase/v2"><Activities><Activity Sport="Biking"><Lap><Track><Trackpoint><Time>2026-11-27T17:30:00Z</Time></Trackpoint></Track></Lap></Activity></Activities></TrainingCenterDatabase>');
    }

    public function testDetectsFormatsIncludingGzip(): void
    {
        self::assertSame('fit', TrackFileFormat::detect('12345.FIT.gz'));
        self::assertSame('tcx', TrackFileFormat::detect('ride.tcx'));
        self::assertSame('gpx', TrackFileFormat::detect('ride.gpx.gz'));
        self::assertNull(TrackFileFormat::detect('photo.jpg.gz'));
        self::assertNull(TrackFileFormat::detect('archive.gz'));
    }

    public function testDecompressesGzip(): void
    {
        $packed = tempnam(sys_get_temp_dir(), 'tcx_gz_');
        file_put_contents($packed, gzencode(self::TCX));

        $unpacked = TrackFileFormat::decompress($packed);

        try {
            self::assertSame(self::TCX, file_get_contents($unpacked));
        } finally {
            @unlink($packed);
            @unlink($unpacked);
        }
    }
}
