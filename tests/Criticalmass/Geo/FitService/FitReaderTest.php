<?php declare(strict_types=1);

namespace Tests\Criticalmass\Geo\FitService;

use App\Criticalmass\Geo\FitService\FitReader;
use App\Criticalmass\Geo\FitService\FitToGpxConverter;
use App\Criticalmass\Geo\TrackFile\TrackFileLimits;
use PHPUnit\Framework\TestCase;

/**
 * Fund G1 (Sicherheitsprüfung 21.12.2026): Die frühere FIT-Bibliothek rechnete je Record
 * max() über alle bisherigen Zeitstempel. 40.000 Records brauchten 3,5 s, 150.000 Records
 * (als .fit.gz 370 Byte) rund 95 s. Diese Tests wären mit ihr rot.
 */
class FitReaderTest extends TestCase
{
    /**
     * Grenze für "schnell": Die quadratische Vorgängerbibliothek brauchte für dieselben
     * präparierten Dateien 4,7 bis 6,2 s (bei 150.000 Records 46 s). Eine Sekunde war auf
     * den geteilten CI-Runnern zu knapp (1,03 s gemessen), drei Sekunden trennen beide
     * Fälle weiterhin sicher.
     */
    private const FAST_SECONDS = 3.0;

    private const string ROAD_CYCLING = __DIR__ . '/fixtures/road-cycling.fit';
    private const string POWER_ANALYSIS = __DIR__ . '/fixtures/power-analysis.fit';

    public function testCraftedFileWithManyTinyRecordsIsReadInLinearTime(): void
    {
        // Knapp unter der Grenze: muss gelesen werden, und zwar schnell.
        $content = FitFileBuilder::tinyRecords(TrackFileLimits::MAX_POINTS);

        $start = microtime(true);
        $activity = (new FitReader())->read($content);
        $seconds = microtime(true) - $start;

        self::assertLessThan(self::FAST_SECONDS, $seconds, sprintf('Reading %d records took %.2f s.', TrackFileLimits::MAX_POINTS, $seconds));
        self::assertArrayHasKey('heart_rate', $activity->records);
        self::assertArrayNotHasKey('position_lat', $activity->records);
    }

    public function testCraftedFileAboveTheRecordLimitIsRejectedQuickly(): void
    {
        $content = FitFileBuilder::tinyRecords(TrackFileLimits::MAX_POINTS + 1);

        $start = microtime(true);

        try {
            (new FitReader())->read($content);
            self::fail('A file with too many records must be rejected.');
        } catch (\RuntimeException $exception) {
            self::assertSame(TrackFileLimits::tooManyPointsMessage(), $exception->getMessage());
        }

        self::assertLessThan(self::FAST_SECONDS, microtime(true) - $start);
    }

    public function testCraftedGzippedFileIsRejectedByTheConverterInUnderASecond(): void
    {
        // Wie im Angriff: wenige hundert Byte gepackt, Hunderttausende Records entpackt.
        $packed = gzencode(FitFileBuilder::tinyRecords(500_000), 9);
        self::assertLessThan(5_000, strlen($packed));

        $path = FitFileBuilder::write(gzdecode($packed));
        $start = microtime(true);

        try {
            (new FitToGpxConverter())->convertFileToGpxFile($path);
            self::fail('The crafted file must be rejected.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('zu viele Punkte', $exception->getMessage());
        } finally {
            @unlink($path);
        }

        self::assertLessThan(self::FAST_SECONDS, microtime(true) - $start);
    }

    public function testMaximumNumberOfRealRecordsIsConvertedInReasonableTime(): void
    {
        $path = FitFileBuilder::write(FitFileBuilder::positionRecords(TrackFileLimits::MAX_POINTS));
        $start = microtime(true);

        try {
            $points = (new FitToGpxConverter())->convertFileToGpxFile($path)->tracks[0]->segments[0]->points;
        } finally {
            @unlink($path);
        }

        self::assertCount(TrackFileLimits::MAX_POINTS, $points);
        self::assertLessThan(5.0, microtime(true) - $start);
    }

    public function testMessagesWithoutRecordsAreLimitedToo(): void
    {
        // Eine Definition ohne Felder: jede Datennachricht ist ein einziges Byte lang.
        $content = (new FitFileBuilder())
            ->definition(0, 21, [])
            ->raw(str_repeat("\x00", FitReader::MAX_MESSAGES + 1))
            ->build();

        $start = microtime(true);

        try {
            (new FitReader())->read($content);
            self::fail('A file with too many messages must be rejected.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('zu viele Nachrichten', $exception->getMessage());
        }

        self::assertLessThan(self::FAST_SECONDS, microtime(true) - $start);
    }

    /**
     * Review zu G1: Eine Definition mit 255 Feldern der Größe 0 machte jede Datennachricht
     * ein Byte lang, aber 255 Schleifendurchläufe teuer. Eine Million Session-Nachrichten
     * (ohne Sportart, also ohne frühes Ende) kosteten so rund 6 s — aus einer 1-KB-Datei.
     */
    public function testSessionMessagesWithManyZeroSizeFieldsAreCheap(): void
    {
        $content = FitFileBuilder::zeroSizeFields(18, FitReader::MAX_MESSAGES - 1);
        self::assertLessThan(2_000, strlen((string) gzencode($content, 9)));

        $start = microtime(true);
        $activity = (new FitReader())->read($content);

        self::assertLessThan(self::FAST_SECONDS, microtime(true) - $start);
        self::assertNull($activity->sport);
        self::assertSame([], $activity->records);
    }

    public function testRecordsWithManyZeroSizeFieldsAreCheap(): void
    {
        $content = FitFileBuilder::zeroSizeFields(20, TrackFileLimits::MAX_POINTS);

        $start = microtime(true);
        $activity = (new FitReader())->read($content);

        self::assertLessThan(self::FAST_SECONDS, microtime(true) - $start);
        self::assertSame([], $activity->records);
    }

    public function testSportIsFoundBehindManyOtherSessionFields(): void
    {
        $fields = array_fill(0, 254, [2, 0, 0x84]);
        $fields[] = [5, 1, 0x00];

        $content = (new FitFileBuilder())
            ->definition(2, 18, $fields)
            ->data(2, chr(2))
            ->build();

        self::assertSame('Cycling', (new FitReader())->read($content)->sport);
    }

    public function testRecordFieldsAreReadWhateverTheirPositionInTheDefinition(): void
    {
        // Unbekannte Felder vor, zwischen und nach den gelesenen verschieben deren Versatz.
        $content = (new FitFileBuilder())
            ->definition(0, 20, [[100, 3, 0x0D], [253, 4, 0x86], [101, 0, 0x02], [3, 1, 0x02], [102, 2, 0x84], [7, 2, 0x84], [103, 1, 0x02]])
            ->data(0, "\x01\x02\x03" . pack('V', 1_000_000_000) . chr(130) . "\xFF\xFF" . pack('v', 250) . "\x09")
            ->build();

        $records = (new FitReader())->read($content)->records;
        $timestamp = 1_000_000_000 + FitFileBuilder::FIT_EPOCH_OFFSET;

        self::assertSame([$timestamp => 130], $records['heart_rate']);
        self::assertSame([$timestamp => 250], $records['power']);
    }

    public function testFileAboveTheSizeLimitIsRejectedBeforeReading(): void
    {
        $path = FitFileBuilder::write(str_repeat("\x00", TrackFileLimits::maxContentBytes('fit') + 1));

        try {
            $this->expectExceptionMessage(TrackFileLimits::tooLargeMessage(TrackFileLimits::maxContentBytes('fit')));
            (new FitReader())->readFile($path);
        } finally {
            @unlink($path);
        }
    }

    public function testRejectsFilesWithoutFitHeader(): void
    {
        $this->expectException(\RuntimeException::class);

        (new FitReader())->read('this is clearly not a FIT file');
    }

    public function testRejectsDataMessagesWithoutDefinition(): void
    {
        $this->expectExceptionMessage('Daten ohne Definition');

        (new FitReader())->read((new FitFileBuilder())->raw("\x03\x01\x02")->build());
    }

    public function testTruncatedFileKeepsTheRecordsBeforeTheCut(): void
    {
        $content = FitFileBuilder::positionRecords(10);
        // Header (14) + Definition (15) + 4 ganze Records (je 13) + ein halber.
        $truncated = substr($content, 0, 14 + 15 + 4 * 13 + 6);

        $activity = (new FitReader())->read($truncated);

        self::assertCount(4, $activity->records['position_lat']);
    }

    public function testDecodesSignedValuesInvalidValuesAndScaling(): void
    {
        $fitTime = 1_000_000_000;
        $content = (new FitFileBuilder())
            ->definition(0, 20, [[253, 4, 0x86], [0, 4, 0x85], [1, 4, 0x85], [2, 2, 0x84], [3, 1, 0x02], [13, 1, 0x01], [6, 2, 0x84], [7, 2, 0x84]])
            // Südhalbkugel, westlich von Greenwich, 12 m Höhe, Puls 140, −5 °C, 5,5 m/s, 250 W.
            ->data(0, pack('V', $fitTime) . pack('V', FitFileBuilder::semicircles(-33.5) & 0xFFFFFFFF) . pack('V', FitFileBuilder::semicircles(-70.25) & 0xFFFFFFFF) . pack('v', (12 + 500) * 5) . chr(140) . chr(-5 & 0xFF) . pack('v', 5500) . pack('v', 250))
            // Ungültige Werte (0xFF…) fehlen im Ergebnis, statt als Zahl aufzutauchen.
            ->data(0, pack('V', $fitTime + 1) . pack('V', 0x7FFFFFFF) . pack('V', 0x7FFFFFFF) . pack('v', 0xFFFF) . chr(0xFF) . chr(0x7F) . pack('v', 0xFFFF) . pack('v', 0xFFFF))
            ->build();

        $records = (new FitReader())->read($content)->records;
        $unix = $fitTime + FitFileBuilder::FIT_EPOCH_OFFSET;

        self::assertSame(-33.5, $records['position_lat'][$unix]);
        self::assertSame(-70.25, $records['position_long'][$unix]);
        self::assertEqualsWithDelta(12.0, $records['altitude'][$unix], 0.0001);
        self::assertSame(140, $records['heart_rate'][$unix]);
        self::assertSame(-5, $records['temperature'][$unix]);
        self::assertEqualsWithDelta(5.5, $records['speed'][$unix], 0.0001);
        self::assertSame(250, $records['power'][$unix]);

        foreach ($records as $field => $values) {
            self::assertArrayNotHasKey($unix + 1, $values, sprintf('Invalid %s must be skipped.', $field));
        }
    }

    public function testReadsBigEndianFiles(): void
    {
        $content = (new FitFileBuilder())
            ->definition(0, 20, [[253, 4, 0x86], [0, 4, 0x85], [1, 4, 0x85]], bigEndian: true)
            ->data(0, pack('N', 1_000_000_000) . pack('N', FitFileBuilder::semicircles(48.1) & 0xFFFFFFFF) . pack('N', FitFileBuilder::semicircles(11.5) & 0xFFFFFFFF))
            ->build();

        $records = (new FitReader())->read($content)->records;

        self::assertSame([1_000_000_000 + FitFileBuilder::FIT_EPOCH_OFFSET => 48.1], $records['position_lat']);
        self::assertSame([1_000_000_000 + FitFileBuilder::FIT_EPOCH_OFFSET => 11.5], $records['position_long']);
    }

    public function testCompressedTimestampsCountOnFromThePreviousRecord(): void
    {
        // Volle Zeit 1000 (untere fünf Bit = 8), dann Versätze 10, 30 und 2 (Überlauf → +32).
        $content = (new FitFileBuilder())
            ->definition(0, 20, [[253, 4, 0x86], [3, 1, 0x02]])
            ->definition(1, 20, [[3, 1, 0x02]])
            ->data(0, pack('V', 1000) . chr(100))
            ->compressedTimestampData(1, 10, chr(101))
            ->compressedTimestampData(1, 30, chr(102))
            ->compressedTimestampData(1, 2, chr(103))
            ->build();

        $heartRates = (new FitReader())->read($content)->records['heart_rate'];
        $base = FitFileBuilder::FIT_EPOCH_OFFSET;

        self::assertSame([$base + 1000 => 100, $base + 1002 => 101, $base + 1022 => 102, $base + 1026 => 103], $heartRates);
    }

    public function testSkipsDeveloperFields(): void
    {
        // Definition mit Entwicklerfeld (Bit 5): 2 Byte Entwicklerdaten je Record.
        $definition = chr(0x60) . "\x00\x00" . pack('v', 20) . chr(2) . chr(253) . chr(4) . chr(0x86) . chr(3) . chr(1) . chr(0x02) . chr(1) . chr(0) . chr(2) . chr(0);
        $content = (new FitFileBuilder())
            ->raw($definition)
            ->data(0, pack('V', 1000) . chr(120) . "\xAA\xBB")
            ->data(0, pack('V', 1001) . chr(121) . "\xCC\xDD")
            ->build();

        $heartRates = (new FitReader())->read($content)->records['heart_rate'];

        self::assertSame([120, 121], array_values($heartRates));
    }

    public function testReadsSportFromSession(): void
    {
        $content = (new FitFileBuilder())
            ->definition(2, 18, [[5, 1, 0x00]])
            ->data(2, chr(1))
            ->build();

        self::assertSame('Running', (new FitReader())->read($content)->sport);
    }

    /**
     * Gegen die Ausgabe der bisherigen Bibliothek: Für die beiden Beispieldateien und 268
     * echte Strava-Exporte war das erzeugte GPX byte-gleich. Hier die Stichproben dazu.
     */
    public function testRoadCyclingFixtureMatchesTheFormerLibrary(): void
    {
        $points = (new FitToGpxConverter())->convertFileToGpxFile(self::ROAD_CYCLING)->tracks[0]->segments[0]->points;

        self::assertCount(4309, $points);
        self::assertSame(46.20247, $points[0]->latitude);
        self::assertSame(6.67311, $points[0]->longitude);
        self::assertEqualsWithDelta(857.8, $points[0]->elevation, 0.0001);
        self::assertSame('2015-07-16T11:52:31+00:00', $points[0]->time->format('c'));
        self::assertSame('2015-07-16T13:46:37+00:00', $points[4308]->time->format('c'));
        self::assertSame(46.20251, $points[4308]->latitude);
    }

    public function testPowerAnalysisFixtureKeepsSensorData(): void
    {
        $gpxFile = (new FitToGpxConverter())->convertFileToGpxFile(self::POWER_ANALYSIS);
        $points = $gpxFile->tracks[0]->segments[0]->points;

        self::assertCount(3043, $points);
        self::assertSame(-11.63576, $points[0]->latitude);
        self::assertSame(166.95095, $points[0]->longitude);

        $extension = $points[0]->extensions->trackPointExtension;
        self::assertSame(92.0, $extension->hr);
        self::assertSame(61.0, $extension->cad);
        self::assertSame(1.378, $extension->speed);
        self::assertSame('53', $points[0]->extensions->unsupported['power']);
        self::assertSame('Cycling', $gpxFile->tracks[0]->type);
    }
}
