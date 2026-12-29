<?php declare(strict_types=1);

namespace Tests\Criticalmass\Image\PhotoManipulator;

use App\Criticalmass\Image\PhotoManipulator\CensorAreaList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * F31: Die Bereichsliste war unbegrenzt und ungeprueft.
 */
final class CensorAreaListTest extends TestCase
{
    public function testValidAreasAreAccepted(): void
    {
        $areas = CensorAreaList::parse([['x' => 10, 'y' => 20, 'width' => 30.5, 'height' => 40]], 800);

        self::assertSame([['x' => 10.0, 'y' => 20.0, 'width' => 30.5, 'height' => 40.0]], $areas);
    }

    public function testTooManyAreasAreRejected(): void
    {
        $area = ['x' => 1, 'y' => 1, 'width' => 1, 'height' => 1];

        self::assertNotNull(CensorAreaList::parse(array_fill(0, CensorAreaList::MAX_AREAS, $area), 800));
        self::assertNull(CensorAreaList::parse(array_fill(0, CensorAreaList::MAX_AREAS + 1, $area), 800));
    }

    /**
     * @return iterable<string, array{mixed, int}>
     */
    public static function invalidInput(): iterable
    {
        $area = ['x' => 1, 'y' => 1, 'width' => 10, 'height' => 10];

        yield 'leer' => [[], 800];
        yield 'kein Array' => ['abc', 800];
        yield 'Objekt statt Liste' => [['a' => $area], 800];
        yield 'Skalar als Bereich' => [[5], 800];
        yield 'fehlende Hoehe' => [[['x' => 1, 'y' => 1, 'width' => 10]], 800];
        yield 'Text statt Zahl' => [[['x' => '1', 'y' => 1, 'width' => 10, 'height' => 10]], 800];
        yield 'negativ' => [[['x' => -1, 'y' => 1, 'width' => 10, 'height' => 10]], 800];
        yield 'Breite null' => [[['x' => 1, 'y' => 1, 'width' => 0, 'height' => 10]], 800];
        yield 'riesig' => [[['x' => 1, 'y' => 1, 'width' => 1e12, 'height' => 10]], 800];
        yield 'rechts neben dem Bild' => [[['x' => 900, 'y' => 1, 'width' => 10, 'height' => 10]], 800];
        yield 'Anzeigebreite null' => [[$area], 0];
        yield 'Anzeigebreite riesig' => [[$area], CensorAreaList::MAX_DISPLAY_WIDTH + 1];
    }

    #[DataProvider('invalidInput')]
    public function testInvalidInputIsRejected(mixed $input, int $displayWidth): void
    {
        self::assertNull(CensorAreaList::parse($input, $displayWidth));
    }
}
