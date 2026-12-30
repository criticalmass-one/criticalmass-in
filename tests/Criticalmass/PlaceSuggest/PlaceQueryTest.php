<?php declare(strict_types=1);

namespace Tests\Criticalmass\PlaceSuggest;

use App\Criticalmass\PlaceSuggest\PlaceQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PlaceQueryTest extends TestCase
{
    public function testTextIsTrimmedAndTheCenterRoundedToAboutAKilometre(): void
    {
        $query = PlaceQuery::fromJson('{"q": "  Lüneburg   Am  Sande ", "lat": 53.247648, "lon": 10.410937}');

        $this->assertNotNull($query);
        $this->assertSame('Lüneburg Am Sande', $query->text);
        $this->assertSame(53.25, $query->latitude);
        $this->assertSame(10.41, $query->longitude);
    }

    public function testTheCenterMayBeMissing(): void
    {
        $query = PlaceQuery::fromJson('{"q": "Gos"}');

        $this->assertNotNull($query);
        $this->assertSame('Gos', $query->text);
        $this->assertNull($query->latitude);
        $this->assertNull($query->longitude);

        $this->assertNotNull(PlaceQuery::fromJson('{"q": "Goslar", "lat": null, "lon": null}'));
        $this->assertSame(52.0, PlaceQuery::fromJson('{"q": "Goslar", "lat": 52, "lon": 10}')?->latitude);
    }

    public function testLengthCountsCharactersNotBytes(): void
    {
        $this->assertNotNull(PlaceQuery::from('Öhr'));
        $this->assertNull(PlaceQuery::from('Öh'));
        $this->assertNotNull(PlaceQuery::from(str_repeat('ü', PlaceQuery::MAX_LENGTH)));
        $this->assertNull(PlaceQuery::from(str_repeat('ü', PlaceQuery::MAX_LENGTH + 1)));
    }

    public function testTheSameQuestionHasTheSameSignature(): void
    {
        $one = PlaceQuery::from('Goslar', 51.9061, 10.4291);
        $other = PlaceQuery::from(' GOSLAR ', 51.9099, 10.4312);

        $this->assertNotNull($one);
        $this->assertNotNull($other);
        $this->assertSame($one->signature(), $other->signature());
        $this->assertNotSame($one->signature(), PlaceQuery::from('Goslar', 51.95, 10.43)?->signature());
        $this->assertNotSame($one->signature(), PlaceQuery::from('Goslar')?->signature());
        $this->assertNotSame($one->signature(), PlaceQuery::from('Goslars', 51.9061, 10.4291)?->signature());
    }

    #[DataProvider('unusable')]
    public function testUnusableRequestsAreRefused(string $json): void
    {
        $this->assertNull(PlaceQuery::fromJson($json));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unusable(): iterable
    {
        yield 'leer' => [''];
        yield 'kein JSON' => ['Goslar'];
        yield 'Liste' => ['["Goslar"]'];
        yield 'Text' => ['"Goslar"'];
        yield 'ohne q' => ['{"lat": 51.9, "lon": 10.4}'];
        yield 'q keine Zeichenkette' => ['{"q": 12345}'];
        yield 'q verschachtelt' => ['{"q": ["Goslar"]}'];
        yield 'zu kurz' => ['{"q": "Go"}'];
        yield 'nur Leerraum' => ['{"q": "  G   "}'];
        yield 'zu lang' => ['{"q": "' . str_repeat('a', PlaceQuery::MAX_LENGTH + 1) . '"}'];
        yield 'Steuerzeichen' => ['{"q": "Gos\u0000lar"}'];
        yield 'nur Breite' => ['{"q": "Goslar", "lat": 51.9}'];
        yield 'nur Länge' => ['{"q": "Goslar", "lon": 10.4}'];
        yield 'Mitte als Text' => ['{"q": "Goslar", "lat": "51.9", "lon": "10.4"}'];
        yield 'Breite außerhalb' => ['{"q": "Goslar", "lat": 91, "lon": 10.4}'];
        yield 'Länge außerhalb' => ['{"q": "Goslar", "lat": 51.9, "lon": 181}'];
        yield 'Null-Insel' => ['{"q": "Goslar", "lat": 0, "lon": 0}'];
        yield 'zu groß' => ['{"q": "Goslar", "x": "' . str_repeat('a', PlaceQuery::MAX_BODY_LENGTH) . '"}'];
        yield 'zu tief' => ['{"q": "Goslar", "x": [[[1]]]}'];
    }
}
