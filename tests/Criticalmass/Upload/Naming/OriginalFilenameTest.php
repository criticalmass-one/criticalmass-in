<?php declare(strict_types=1);

namespace Tests\Criticalmass\Upload\Naming;

use App\Criticalmass\Upload\Naming\OriginalFilename;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OriginalFilenameTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function names(): iterable
    {
        yield 'gewöhnlich' => ['Müllers Tour (2).gpx', 'Müllers Tour (2).gpx'];
        yield 'Steuerzeichen' => ["Tour\0 am\r\nFreitag\x7F.gpx", 'Tour amFreitag.gpx'];
        yield 'Schreibrichtung' => ["Tour\u{202E}xpg.gpx", 'Tourxpg.gpx'];
        yield 'kein UTF-8' => ["M\xFCller.jpg", 'M?ller.jpg'];
        yield 'Pfad' => ['C:\\Fotos\\2026/bild.jpg', 'bild.jpg'];
        yield 'zu lang' => [str_repeat('ü', 300) . '.jpeg', str_repeat('ü', 250) . '.jpeg'];
        yield 'zu lang, gepackt' => [str_repeat('a', 300) . '.gpx.gz', str_repeat('a', 248) . '.gpx.gz'];
        yield 'zu lang ohne Endung' => [str_repeat('a', 300), str_repeat('a', 255)];
    }

    #[DataProvider('names')]
    public function testNamesAreCleanedAndFitTheColumn(string $name, string $expected): void
    {
        self::assertSame($expected, OriginalFilename::clean($name));
        self::assertLessThanOrEqual(OriginalFilename::MAX_LENGTH, mb_strlen(OriginalFilename::clean($name)));
    }
}
