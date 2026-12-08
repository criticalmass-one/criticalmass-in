<?php declare(strict_types=1);

namespace Tests\Criticalmass\Geo\GpxService;

use App\Criticalmass\Geo\FitService\FitToGpxConverter;
use App\Criticalmass\Geo\GpxService\TrackPointSensors;
use App\Criticalmass\Geo\TcxService\TcxToGpxConverter;
use phpGPX\Models\GpxFile;
use phpGPX\Models\Point;
use phpGPX\phpGPX;
use PHPUnit\Framework\TestCase;

/**
 * Die Messwerte müssen das Speichern als GPX überstehen: Jeder Test schreibt die Datei
 * und liest sie wieder ein, wie es beim Upload und später beim Anzeigen geschieht.
 */
class TrackPointSensorsTest extends TestCase
{
    private const string FIT_FIXTURE = __DIR__ . '/../FitService/fixtures/road-cycling.fit';

    public function testFitKeepsHeartRateTemperatureAndSpeed(): void
    {
        $gpxFile = (new FitToGpxConverter())->convertFileToGpxFile(self::FIT_FIXTURE);
        $xml = (string) $gpxFile->toXML()->saveXML();
        self::assertGreaterThan(substr_count($xml, '<trkpt') * 0.9, substr_count($xml, '<gpxtpx:hr>'));

        $points = $this->roundTrip($gpxFile);

        $extension = $points[600]->extensions->trackPointExtension;
        self::assertEqualsWithDelta(158.0, $extension->hr, 0.1);
        self::assertEqualsWithDelta(35.0, $extension->aTemp, 0.1);
        // 17,158 km/h aus der Datei, als m/s gespeichert.
        self::assertEqualsWithDelta(17.158 / 3.6, $extension->speed, 0.001);
    }

    public function testTcxKeepsHeartRateCadenceSpeedAndPower(): void
    {
        $tcx = <<<'XML'
            <TrainingCenterDatabase xmlns="http://www.garmin.com/xmlschemas/TrainingCenterDatabase/v2" xmlns:ns3="http://www.garmin.com/xmlschemas/ActivityExtension/v2">
              <Activities><Activity Sport="Biking"><Lap><Track>
                <Trackpoint><Time>2026-10-03T08:00:00Z</Time><Position><LatitudeDegrees>51.96</LatitudeDegrees><LongitudeDegrees>7.62</LongitudeDegrees></Position>
                  <HeartRateBpm><Value>151</Value></HeartRateBpm><Cadence>88</Cadence>
                  <Extensions><ns3:TPX><ns3:Speed>9.5</ns3:Speed><ns3:Watts>243</ns3:Watts></ns3:TPX></Extensions></Trackpoint>
                <Trackpoint><Time>2026-10-03T08:00:01Z</Time><Position><LatitudeDegrees>51.9601</LatitudeDegrees><LongitudeDegrees>7.6201</LongitudeDegrees></Position></Trackpoint>
              </Track></Lap></Activity></Activities>
            </TrainingCenterDatabase>
            XML;

        $points = $this->roundTrip((new TcxToGpxConverter())->convertStringToGpxFile($tcx));

        $extension = $points[0]->extensions->trackPointExtension;
        self::assertEqualsWithDelta(151.0, $extension->hr, 0.1);
        self::assertEqualsWithDelta(88.0, $extension->cad, 0.1);
        self::assertEqualsWithDelta(9.5, $extension->speed, 0.001);
        self::assertSame('243', $points[0]->extensions->unsupported['power']);
        self::assertStringNotContainsString('<extensions/>', (string) (new TcxToGpxConverter())->convertStringToGpxFile($tcx)->toXML()->saveXML(), 'Ein Punkt ohne Messwerte bekommt keine leere Erweiterung.');
    }

    public function testGarminPowerExtensionBecomesPlainPower(): void
    {
        $gpx = <<<'XML'
            <?xml version="1.0"?>
            <gpx version="1.1" creator="Garmin" xmlns="http://www.topografix.com/GPX/1/1" xmlns:gpxtpx="http://www.garmin.com/xmlschemas/TrackPointExtension/v1" xmlns:pwr="http://www.garmin.com/xmlschemas/PowerExtension/v1">
              <trk><trkseg><trkpt lat="51.96" lon="7.62"><time>2026-10-03T08:00:00Z</time>
                <extensions><pwr:PowerInWatts>251</pwr:PowerInWatts><gpxtpx:TrackPointExtension><gpxtpx:hr>150</gpxtpx:hr></gpxtpx:TrackPointExtension></extensions>
              </trkpt></trkseg></trk>
            </gpx>
            XML;

        $gpxFile = (new phpGPX())->parse($gpx);
        TrackPointSensors::normalize($gpxFile);

        $xml = $gpxFile->toXML()->saveXML();
        self::assertStringNotContainsString('pwr:', $xml, 'Ein Präfix ohne Deklaration ergäbe ungültiges XML.');

        $points = $this->roundTrip($gpxFile);
        self::assertSame('251', $points[0]->extensions->unsupported['power']);
        self::assertEqualsWithDelta(150.0, $points[0]->extensions->trackPointExtension->hr, 0.1);
    }

    /**
     * @return list<Point>
     */
    private function roundTrip(GpxFile $gpxFile): array
    {
        $xml = (string) $gpxFile->toXML()->saveXML();

        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        simplexml_load_string($xml);
        $errors = libxml_get_errors();
        libxml_use_internal_errors($previous);
        self::assertSame([], $errors, 'Das gespeicherte GPX muss gültiges XML sein.');

        return array_values((new phpGPX())->parse($xml)->tracks[0]->segments[0]->points);
    }
}
