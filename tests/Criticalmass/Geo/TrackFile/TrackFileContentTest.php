<?php declare(strict_types=1);

namespace Tests\Criticalmass\Geo\TrackFile;

use App\Criticalmass\Geo\FitService\FitToGpxConverter;
use App\Criticalmass\Geo\TcxService\TcxToGpxConverter;
use App\Criticalmass\Geo\TrackFile\TrackFileContent;
use App\Criticalmass\Geo\TrackFile\TrackFileNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * #1395: Das Format steht in der Datei, nicht im Namen und nicht im MIME-Typ.
 */
class TrackFileContentTest extends TestCase
{
    private const string FIT_FIXTURE = __DIR__ . '/../FitService/fixtures/road-cycling.fit';

    private const string GPX = '<gpx version="1.1" creator="test"><trk><trkseg><trkpt lat="53.5" lon="10.0"><time>2024-06-01T19:00:00Z</time></trkpt></trkseg></trk></gpx>';

    private const string TCX = '<TrainingCenterDatabase xmlns="http://www.garmin.com/xmlschemas/TrainingCenterDatabase/v2"><Activities><Activity Sport="Biking"><Lap><Track><Trackpoint><Time>2024-06-01T19:00:00Z</Time><Position><LatitudeDegrees>53.5</LatitudeDegrees><LongitudeDegrees>10.0</LongitudeDegrees></Position></Trackpoint></Track></Lap></Activity></Activities></TrainingCenterDatabase>';

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function contents(): iterable
    {
        yield 'gpx' => [self::GPX, 'gpx'];
        yield 'gpx with declaration' => ['<?xml version="1.0" encoding="UTF-8"?>' . "\n" . self::GPX, 'gpx'];
        yield 'gpx with byte order mark' => ["\xEF\xBB\xBF" . '<?xml version="1.0"?>' . self::GPX, 'gpx'];
        yield 'gpx after a comment naming another format' => ['<!-- <TrainingCenterDatabase> --> ' . self::GPX, 'gpx'];
        yield 'gpx with prefix' => ['<g:gpx xmlns:g="http://www.topografix.com/GPX/1/1"/>', 'gpx'];
        yield 'tcx' => ["\r\n  " . self::TCX, 'tcx'];
        yield 'fit' => [(string) file_get_contents(self::FIT_FIXTURE), 'fit'];
        yield 'empty' => ['', null];
        yield 'shorter than a signature' => ["\x0E", null];
        yield 'text' => ['gpx', null];
        yield 'html' => ['<html><gpx></gpx></html>', null];
        yield 'similar root element' => ['<gpxx version="1.1"/>', null];
        yield 'open comment' => ['<!-- ' . self::GPX, null];
        yield 'elf' => ["\x7FELF" . str_repeat("\x01", 60), null];
        yield 'fit marker without a fit header' => ["\x7FELF" . "\x00\x00\x00\x00" . '.FIT', null];
    }

    #[DataProvider('contents')]
    public function testFormatIsReadFromTheContent(string $content, ?string $expected): void
    {
        self::assertSame($expected, TrackFileContent::detectFormat($this->file($content)));
    }

    /**
     * @return iterable<string, array{string, string, string, bool}>
     */
    public static function misnamedFiles(): iterable
    {
        $fit = (string) file_get_contents(self::FIT_FIXTURE);

        yield 'fit named gpx' => [$fit, 'ride.gpx', 'fit', false];
        yield 'tcx named gpx' => [self::TCX, 'ride.gpx', 'tcx', false];
        yield 'gpx named fit' => [self::GPX, 'ride.fit', 'gpx', false];
        yield 'packed gpx without .gz' => [(string) gzencode(self::GPX), 'ride.gpx', 'gpx', true];
        yield 'packed fit named gpx' => [(string) gzencode($fit), 'ride.gpx', 'fit', true];
        yield 'unpacked gpx still named .gz' => [self::GPX, 'ride.gpx.gz', 'gpx', true];
    }

    #[DataProvider('misnamedFiles')]
    public function testAMisnamedFileIsReadAsWhatItIs(string $content, string $name, string $format, bool $compressed): void
    {
        $path = $this->file($content);
        $normalizer = new TrackFileNormalizer(new FitToGpxConverter(), new TcxToGpxConverter());

        $normalized = $normalizer->normalize($path, $name);

        self::assertSame($format, $normalized->format);
        self::assertSame($compressed, $normalized->compressed);
        self::assertStringContainsString('<trkpt', $normalized->gpxXml);
        self::assertNotSame([], $normalizer->loadGpxFile($path, $name)->tracks);
    }

    private function file(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'track_content_');
        file_put_contents($path, $content);
        $this->files[] = $path;

        return $path;
    }
}
