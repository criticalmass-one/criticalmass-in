<?php declare(strict_types=1);

namespace Tests\Criticalmass\Geo\TrackFile;

use App\Criticalmass\Geo\FitService\FitToGpxConverter;
use App\Criticalmass\Geo\TcxService\TcxToGpxConverter;
use App\Criticalmass\Geo\TrackFile\TrackFileLimits;
use App\Criticalmass\Geo\TrackFile\TrackFileNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Criticalmass\Geo\FitService\FitFileBuilder;

/**
 * Die DTD-Sperre und die Zählgrenzen des Normalizers lesen die Rohbytes. libxml liest aber
 * auch UTF-16, UTF-32, UTF-7 und EBCDIC — dort sieht ein „<!DOCTYPE“ in Bytes anders aus,
 * und die Prüfungen liefen ins Leere. Solche Dateien werden deshalb abgelehnt, bevor
 * gezählt oder geparst wird; was Geräte und Strava wirklich schreiben, bleibt erlaubt.
 */
class TrackFileEncodingGuardTest extends TestCase
{
    private const string DOCTYPE = '<!DOCTYPE gpx [<!ENTITY a "aaaa">]>';

    private const string POINT = '<trkpt lat="53.5" lon="10.0"><time>2024-06-01T19:00:00Z</time></trkpt>';

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    /**
     * Der Befund selbst: Die Bytes einer UTF-16-Datei enthalten kein „<!DOCTYPE“ und kein
     * „<trkpt“, libxml liest DTD, Entität und Punkte trotzdem.
     */
    public function testLibxmlReadsWhatAByteScanCannotSee(): void
    {
        $xml = self::utf16le('<?xml version="1.0" encoding="UTF-16"?>' . self::DOCTYPE . self::gpx(4, '&a;'));

        self::assertFalse(stripos($xml, '<!DOCTYPE'));
        self::assertSame(0, substr_count($xml, '<trkpt'));

        $previous = libxml_use_internal_errors(true);
        $document = simplexml_load_string($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        self::assertInstanceOf(\SimpleXMLElement::class, $document);
        self::assertCount(4, $document->trk->trkseg->trkpt);
        self::assertSame('aaaa', (string) $document->metadata->name);
    }

    /**
     * Je Kodierung eine Funktion, die ein ASCII-Dokument (ohne XML-Deklaration) so ablegt,
     * wie libxml es in dieser Kodierung erkennt. Von Hand gebaut, damit der Test nicht von
     * den Zeichensätzen der iconv-Bibliothek abhängt.
     *
     * @return iterable<string, array{0: \Closure(string): string}>
     */
    public static function foreignEncodings(): iterable
    {
        yield 'UTF-16LE mit BOM' => [static fn (string $body): string => "\xFF\xFE" . self::utf16le('<?xml version="1.0" encoding="UTF-16"?>' . $body)];
        yield 'UTF-16BE mit BOM' => [static fn (string $body): string => "\xFE\xFF" . self::utf16be('<?xml version="1.0" encoding="UTF-16"?>' . $body)];
        yield 'UTF-16LE mit BOM, ohne Deklaration' => [static fn (string $body): string => "\xFF\xFE" . self::utf16le($body)];
        yield 'UTF-16LE ohne BOM, mit Deklaration' => [static fn (string $body): string => self::utf16le('<?xml version="1.0" encoding="UTF-16LE"?>' . $body)];
        yield 'UTF-16BE ohne BOM, mit Deklaration' => [static fn (string $body): string => self::utf16be('<?xml version="1.0" encoding="UTF-16BE"?>' . $body)];
        yield 'UTF-32LE mit BOM' => [static fn (string $body): string => "\xFF\xFE\x00\x00" . self::utf32le('<?xml version="1.0" encoding="UTF-32"?>' . $body)];
        yield 'UTF-32BE mit BOM' => [static fn (string $body): string => "\x00\x00\xFE\xFF" . self::utf32be('<?xml version="1.0" encoding="UTF-32"?>' . $body)];
        yield 'UTF-32LE ohne BOM' => [static fn (string $body): string => self::utf32le('<?xml version="1.0" encoding="UTF-32LE"?>' . $body)];
        yield 'UTF-32BE ohne BOM' => [static fn (string $body): string => self::utf32be('<?xml version="1.0" encoding="UTF-32BE"?>' . $body)];
        yield 'UTF-7 laut Deklaration' => [static fn (string $body): string => '<?xml version="1.0" encoding="UTF-7"?>' . self::utf7($body)];
        yield 'UTF-7 laut Deklaration, hinter UTF-8-BOM' => [static fn (string $body): string => "\xEF\xBB\xBF" . '<?xml version="1.0" encoding="UTF-7"?>' . self::utf7($body)];
        yield 'UTF-7, Deklaration mit Leerraum und einfachen Anführungszeichen' => [static fn (string $body): string => "<?xml\tversion='1.0'\nencoding = 'utf-7' ?>" . self::utf7($body)];
        yield 'UTF-7 hinter führendem Leerraum (TCX wird vor dem Parsen getrimmt)' => [static fn (string $body): string => " \r\n\t" . '<?xml version="1.0" encoding="UTF-7"?>' . self::utf7($body)];
        // 4C 6F A7 94 ist „<?xm“ in EBCDIC; daran erkennt libxml die Kodierung ohne BOM.
        yield 'EBCDIC' => [static fn (string $body): string => "\x4C\x6F\xA7\x94" . self::utf7($body)];
        yield 'EBCDIC hinter führendem Leerraum' => [static fn (string $body): string => "\n\x4C\x6F\xA7\x94" . self::utf7($body)];
    }

    /**
     * @param \Closure(string): string $encode
     */
    #[DataProvider('foreignEncodings')]
    public function testDoctypeInAForeignEncodingIsRejected(\Closure $encode): void
    {
        $xml = $encode(self::DOCTYPE . self::gpx(4, '&a;'));

        self::assertFalse(stripos($xml, '<!DOCTYPE'), 'Die DTD-Sperre allein sieht die DTD in diesen Bytes nicht.');

        foreach (['gpx', 'tcx'] as $format) {
            try {
                TrackFileNormalizer::assertXmlLimits($xml, $format);
                self::fail(sprintf('Als %s muss die Datei abgelehnt werden.', $format));
            } catch (\RuntimeException $exception) {
                self::assertSame(TrackFileNormalizer::UNSUPPORTED_ENCODING_MESSAGE, $exception->getMessage());
            }
        }
    }

    /**
     * @param \Closure(string): string $encode
     */
    #[DataProvider('foreignEncodings')]
    public function testMorePointsThanAllowedInAForeignEncodingAreRejected(\Closure $encode): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(TrackFileNormalizer::UNSUPPORTED_ENCODING_MESSAGE);

        TrackFileNormalizer::assertXmlLimits($encode('<gpx><trk><trkseg>' . str_repeat('<trkpt/>', TrackFileLimits::MAX_POINTS + 1) . '</trkseg></trk></gpx>'), 'gpx');
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function foreignDeclarations(): iterable
    {
        yield 'UTF-16 nur behauptet' => ['<?xml version="1.0" encoding="UTF-16"?>'];
        yield 'EBCDIC nur behauptet' => ['<?xml version="1.0" encoding="IBM037"?>'];
        yield 'Shift_JIS' => ['<?xml version="1.0" encoding="Shift_JIS"?>'];
        yield 'ISO-2022-JP' => ['<?xml version="1.0" encoding="ISO-2022-JP" standalone="yes"?>'];
        yield 'HZ' => ['<?xml version="1.0" encoding="HZ-GB-2312"?>'];
        yield 'Name mit Leerzeichen' => ['<?xml version="1.0" encoding="UTF-8 "?>'];
        yield 'ohne Anführungszeichen' => ['<?xml version="1.0" encoding=UTF-7?>'];
        yield 'zwei Angaben' => ['<?xml version="1.0" encoding="UTF-8" encoding="UTF-7"?>'];
        yield 'Deklaration ohne Ende' => ['<?xml version="1.0" encoding="UTF-7"'];
    }

    #[DataProvider('foreignDeclarations')]
    public function testOtherDeclaredEncodingsAreRejected(string $declaration): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(TrackFileNormalizer::UNSUPPORTED_ENCODING_MESSAGE);

        TrackFileNormalizer::assertXmlLimits($declaration . self::gpx(4), 'gpx');
    }

    public function testNulBytesInsideTheDocumentAreRejected(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(TrackFileNormalizer::UNSUPPORTED_ENCODING_MESSAGE);

        TrackFileNormalizer::assertXmlLimits(str_replace('<trk>', "<trk>\x00", self::gpx(4)), 'gpx');
    }

    /**
     * Jeder Weg durch den Normalizer prüft — auch nach dem Entpacken, und bei TCX ebenso.
     *
     * @return iterable<string, array{0: string, 1: string, 2: bool}>
     */
    public static function entryPoints(): iterable
    {
        foreach (['normalize', 'loadGpxFile', 'loadSensorFile'] as $method) {
            foreach (['ride.gpx', 'ride.gpx.gz', 'ride.tcx', 'ride.tcx.gz', 'ride'] as $name) {
                if ('loadSensorFile' === $method && !str_contains($name, 'tcx')) {
                    continue;
                }

                yield $method . ' ' . $name => [$method, $name, str_ends_with($name, '.gz')];
            }
        }
    }

    #[DataProvider('entryPoints')]
    public function testEveryEntryPointRejectsUtf16(string $method, string $originalName, bool $compressed): void
    {
        $xml = "\xFF\xFE" . self::utf16le('<?xml version="1.0" encoding="UTF-16"?>' . self::DOCTYPE . (str_contains($originalName, 'tcx') ? self::tcx(60) : self::gpx(60, '&a;')));
        $path = $this->file($compressed ? (string) gzencode($xml) : $xml);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(TrackFileNormalizer::UNSUPPORTED_ENCODING_MESSAGE);

        $this->normalizer()->{$method}($path, $originalName);
    }

    /**
     * Köpfe, wie Geräte, Strava, Komoot und ältere Windows-Programme sie schreiben.
     *
     * @return iterable<string, array{0: string}>
     */
    public static function usualHeaders(): iterable
    {
        yield 'UTF-8 (Strava, Komoot, Garmin Connect)' => ['<?xml version="1.0" encoding="UTF-8"?>' . "\n"];
        yield 'utf-8 klein' => ['<?xml version="1.0" encoding="utf-8"?>'];
        yield 'UTF-8 mit standalone (Garmin-Geräte)' => ['<?xml version="1.0" encoding="UTF-8" standalone="no" ?>' . "\r\n"];
        yield 'einfache Anführungszeichen' => ["<?xml version='1.0' encoding='UTF-8' standalone='yes' ?>"];
        yield 'Leerraum um das Gleichheitszeichen' => ['<?xml version = "1.0" encoding = "UTF-8" ?>'];
        yield 'Deklaration ohne encoding' => ['<?xml version="1.0"?>'];
        yield 'ohne Deklaration' => [''];
        yield 'UTF-8-BOM mit Deklaration' => ["\xEF\xBB\xBF" . '<?xml version="1.0" encoding="UTF-8"?>'];
        yield 'UTF-8-BOM ohne Deklaration' => ["\xEF\xBB\xBF"];
        yield 'US-ASCII' => ['<?xml version="1.0" encoding="US-ASCII"?>'];
        yield 'ISO-8859-1' => ['<?xml version="1.0" encoding="ISO-8859-1"?>'];
        yield 'iso-8859-1 klein' => ['<?xml version="1.0" encoding="iso-8859-1"?>'];
        yield 'ISO-8859-15' => ['<?xml version="1.0" encoding="ISO-8859-15"?>'];
        yield 'windows-1252' => ['<?xml version="1.0" encoding="windows-1252"?>'];
        yield 'Kommentar vor dem Wurzelelement' => ['<?xml version="1.0" encoding="UTF-8"?><!-- encoding="UTF-16" -->'];
    }

    #[DataProvider('usualHeaders')]
    public function testUsualHeadersStayAllowed(string $header): void
    {
        $gpx = $header . self::gpx(60);

        TrackFileNormalizer::assertXmlLimits($gpx, 'gpx');

        $normalized = $this->normalizer()->normalize($this->file($gpx), 'ride.gpx');

        self::assertSame($gpx, $normalized->gpxXml, 'Eine ungepackte GPX-Datei kommt unverändert zurück.');
        self::assertFalse($normalized->isConverted());

        $unpacked = $this->normalizer()->normalize($this->file((string) gzencode($gpx)), 'ride.gpx.gz');

        self::assertSame($gpx, $unpacked->gpxXml);
    }

    /**
     * Was im Dokument steht, entscheidet nicht über die Kodierung: Umlaute, das Wort
     * „encoding“ und ein „+ADw-“ im Text sind harmlos.
     */
    public function testContentThatOnlyLooksLikeAnEncodingStaysAllowed(): void
    {
        $gpx = '<?xml version="1.0" encoding="UTF-8"?>' . self::gpx(60, 'Lüneburg — encoding="UTF-16" +ADw-b+AD4-');

        TrackFileNormalizer::assertXmlLimits($gpx, 'gpx');
        TrackFileNormalizer::assertXmlLimits(self::gpx(60, '<?xml version="1.0" encoding="UTF-7"?>'), 'gpx');

        $file = $this->normalizer()->loadGpxFile($this->file($gpx), 'ride.gpx');

        self::assertCount(60, $file->tracks[0]->segments[0]->points);
        self::assertSame('Lüneburg — encoding="UTF-16" +ADw-b+AD4-', $file->metadata?->name);
    }

    /**
     * Manche Geräte füllen den letzten Block der Datei mit Nullbytes auf. libxml hört dort
     * auf zu lesen, die Datei war also immer lesbar — und in UTF-16 oder UTF-32 kann eine
     * Datei so nicht aussehen, weil dort schon das erste Zeichen ein Nullbyte mitbringt.
     */
    public function testTrailingNulPaddingStaysAllowed(): void
    {
        TrackFileNormalizer::assertXmlLimits('<?xml version="1.0" encoding="UTF-8"?>' . self::gpx(60) . str_repeat("\x00", 512), 'gpx');

        $this->addToAssertionCount(1);
    }

    /**
     * Strava legt TCX-Originale oft mit Leerzeichen vor der Deklaration ab.
     */
    public function testTcxWithLeadingWhitespaceStillConverts(): void
    {
        $tcx = "          \n" . '<?xml version="1.0" encoding="UTF-8"?>' . self::tcx(60);

        foreach (['ride.tcx' => $tcx, 'ride.tcx.gz' => (string) gzencode($tcx)] as $name => $content) {
            $normalized = $this->normalizer()->normalize($this->file($content), $name);

            self::assertSame('tcx', $normalized->format);
            self::assertSame(60, substr_count($normalized->gpxXml, '<trkpt'));
        }
    }

    /**
     * FIT ist binär und voller Nullbytes; die Prüfung gilt nur für die XML-Formate.
     */
    public function testFitFilesAreNotAffected(): void
    {
        $path = __DIR__ . '/../FitService/fixtures/road-cycling.fit';

        self::assertStringContainsString("\x00", (string) file_get_contents($path));
        self::assertSame(4309, substr_count($this->normalizer()->normalize($path, 'road-cycling.fit')->gpxXml, '<trkpt'));
        self::assertSame(4309, substr_count($this->normalizer()->normalize($this->file((string) gzencode((string) file_get_contents($path))), 'road-cycling.fit.gz')->gpxXml, '<trkpt'));
    }

    private static function gpx(int $points, string $name = 'Feierabendrunde'): string
    {
        return '<gpx version="1.1" creator="test" xmlns="http://www.topografix.com/GPX/1/1"><metadata><name>' . $name . '</name></metadata><trk><trkseg>' . str_repeat(self::POINT, $points) . '</trkseg></trk></gpx>';
    }

    private static function tcx(int $points): string
    {
        $point = '<Trackpoint><Time>2024-06-01T19:00:00Z</Time><Position><LatitudeDegrees>53.5</LatitudeDegrees><LongitudeDegrees>10.0</LongitudeDegrees></Position></Trackpoint>';

        return '<TrainingCenterDatabase xmlns="http://www.garmin.com/xmlschemas/TrainingCenterDatabase/v2"><Activities><Activity Sport="Biking"><Lap><Track>' . str_repeat($point, $points) . '</Track></Lap></Activity></Activities></TrainingCenterDatabase>';
    }

    private static function utf16le(string $ascii): string
    {
        return chunk_split($ascii, 1, "\x00");
    }

    private static function utf16be(string $ascii): string
    {
        return "\x00" . substr(chunk_split($ascii, 1, "\x00"), 0, -1);
    }

    private static function utf32le(string $ascii): string
    {
        return chunk_split($ascii, 1, "\x00\x00\x00");
    }

    private static function utf32be(string $ascii): string
    {
        return "\x00\x00\x00" . substr(chunk_split($ascii, 1, "\x00\x00\x00"), 0, -3);
    }

    /**
     * Nur die Zeichen, an denen die Prüfungen hängen — in UTF-7 dürfen sie auch so stehen.
     */
    private static function utf7(string $ascii): string
    {
        return str_replace(['+', '<', '!', '='], ['+-', '+ADw-', '+ACE-', '+AD0-'], $ascii);
    }

    private function normalizer(): TrackFileNormalizer
    {
        return new TrackFileNormalizer(new FitToGpxConverter(), new TcxToGpxConverter());
    }

    private function file(string $content): string
    {
        $path = FitFileBuilder::write($content, '.track');
        $this->files[] = $path;

        return $path;
    }
}
