<?php declare(strict_types=1);

namespace Tests\Criticalmass\Image\PhotoPlacement;

use App\Criticalmass\Image\PhotoPlacement\PhotoPositionList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PhotoPositionListTest extends TestCase
{
    public function testPositionsAreReturnedAsFloats(): void
    {
        $positions = PhotoPositionList::parse([
            ['id' => 12, 'latitude' => 53.5611, 'longitude' => 9.9895],
            ['id' => 13, 'latitude' => -33, 'longitude' => 151],
        ]);

        self::assertSame([
            ['id' => 12, 'latitude' => 53.5611, 'longitude' => 9.9895],
            ['id' => 13, 'latitude' => -33.0, 'longitude' => 151.0],
        ], $positions);
    }

    public function testTwoNullsRemoveThePosition(): void
    {
        self::assertSame(
            [['id' => 5, 'latitude' => null, 'longitude' => null]],
            PhotoPositionList::parse([['id' => 5, 'latitude' => null, 'longitude' => null]]),
        );
    }

    public function testTheEdgesOfTheGlobeAreAccepted(): void
    {
        self::assertNotNull(PhotoPositionList::parse([
            ['id' => 1, 'latitude' => 90, 'longitude' => 180],
            ['id' => 2, 'latitude' => -90.0, 'longitude' => -180.0],
            ['id' => 3, 'latitude' => 0.000001, 'longitude' => -0.000001],
        ]));
    }

    public function testTheOrderOfKeysDoesNotMatter(): void
    {
        self::assertSame(
            [['id' => 5, 'latitude' => 1.5, 'longitude' => 2.5]],
            PhotoPositionList::parse([['longitude' => 2.5, 'id' => 5, 'latitude' => 1.5]]),
        );
    }

    public function testTheLargestListIsAccepted(): void
    {
        $entries = [];

        for ($id = 1; $id <= PhotoPositionList::MAX_ENTRIES; ++$id) {
            $entries[] = ['id' => $id, 'latitude' => 53.5, 'longitude' => 10.0];
        }

        self::assertCount(PhotoPositionList::MAX_ENTRIES, PhotoPositionList::parse($entries) ?? []);

        $entries[] = ['id' => PhotoPositionList::MAX_ENTRIES + 1, 'latitude' => 53.5, 'longitude' => 10.0];

        self::assertNull(PhotoPositionList::parse($entries));
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidLists(): iterable
    {
        $valid = ['id' => 1, 'latitude' => 53.5, 'longitude' => 10.0];

        yield 'kein Feld' => [null];
        yield 'Text' => ['[]'];
        yield 'Zahl' => [5];
        yield 'leere Liste' => [[]];
        yield 'Objekt statt Liste' => [['a' => $valid]];
        yield 'Liste mit Luecke' => [[1 => $valid]];
        yield 'Eintrag ist Text' => [['x']];
        yield 'Eintrag ist null' => [[null]];
        yield 'Eintrag ist Liste' => [[[1, 53.5, 10.0]]];
        yield 'id fehlt' => [[['latitude' => 53.5, 'longitude' => 10.0]]];
        yield 'latitude fehlt' => [[['id' => 1, 'longitude' => 10.0]]];
        yield 'longitude fehlt' => [[['id' => 1, 'latitude' => 53.5]]];
        yield 'zusaetzlicher Schluessel' => [[$valid + ['enabled' => true]]];
        yield 'id als Text' => [[['id' => '1'] + $valid]];
        yield 'id als Kommazahl' => [[['id' => 1.0] + $valid]];
        yield 'id null' => [[['id' => null] + $valid]];
        yield 'id 0' => [[['id' => 0] + $valid]];
        yield 'id negativ' => [[['id' => -3] + $valid]];
        yield 'id als Liste' => [[['id' => [1]] + $valid]];
        yield 'id doppelt' => [[$valid, ['id' => 1, 'latitude' => 48.1, 'longitude' => 11.5]]];
        yield 'id doppelt, einmal leer' => [[$valid, ['id' => 1, 'latitude' => null, 'longitude' => null]]];
        yield 'nur Breite null' => [[['id' => 1, 'latitude' => null, 'longitude' => 10.0]]];
        yield 'nur Laenge null' => [[['id' => 1, 'latitude' => 53.5, 'longitude' => null]]];
        yield 'Breite als Text' => [[['id' => 1, 'latitude' => '53.5', 'longitude' => 10.0]]];
        yield 'Laenge als Text' => [[['id' => 1, 'latitude' => 53.5, 'longitude' => '10']]];
        yield 'Breite als Wahrheitswert' => [[['id' => 1, 'latitude' => true, 'longitude' => 10.0]]];
        yield 'Breite als Liste' => [[['id' => 1, 'latitude' => [53.5], 'longitude' => 10.0]]];
        yield 'Breite zu gross' => [[['id' => 1, 'latitude' => 90.000001, 'longitude' => 10.0]]];
        yield 'Breite zu klein' => [[['id' => 1, 'latitude' => -91, 'longitude' => 10.0]]];
        yield 'Laenge zu gross' => [[['id' => 1, 'latitude' => 53.5, 'longitude' => 180.000001]]];
        yield 'Laenge zu klein' => [[['id' => 1, 'latitude' => 53.5, 'longitude' => -999]]];
        yield 'Null-Insel' => [[['id' => 1, 'latitude' => 0, 'longitude' => 0]]];
        yield 'Breite genau 0' => [[['id' => 1, 'latitude' => 0.0, 'longitude' => 10.0]]];
        yield 'Laenge genau 0' => [[['id' => 1, 'latitude' => 53.5, 'longitude' => 0]]];
        yield 'minus null' => [[['id' => 1, 'latitude' => -0.0, 'longitude' => 10.0]]];
        yield 'unendlich' => [[['id' => 1, 'latitude' => INF, 'longitude' => 10.0]]];
        yield 'keine Zahl' => [[['id' => 1, 'latitude' => NAN, 'longitude' => 10.0]]];
        yield 'ein kaputter Eintrag unter gueltigen' => [[$valid, ['id' => 2, 'latitude' => 95, 'longitude' => 10.0], ['id' => 3] + $valid]];
    }

    #[DataProvider('invalidLists')]
    public function testInvalidListsAreRefusedAsAWhole(mixed $entries): void
    {
        self::assertNull(PhotoPositionList::parse($entries));
    }
}
