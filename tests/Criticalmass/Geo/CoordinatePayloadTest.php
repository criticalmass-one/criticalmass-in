<?php declare(strict_types=1);

namespace Tests\Criticalmass\Geo;

use App\Criticalmass\Geo\CoordinatePayload;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CoordinatePayloadTest extends TestCase
{
    /** @param list<string> $fields */
    #[DataProvider('payloadProvider')]
    public function testCoordinatesAreChecked(string $json, array $fields): void
    {
        self::assertSame($fields, array_keys(CoordinatePayload::errors(json_decode($json, true, flags: JSON_THROW_ON_ERROR))));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function payloadProvider(): iterable
    {
        yield 'none' => ['{}', []];
        yield 'null' => ['{"latitude": null, "longitude": null}', []];
        yield 'usual' => ['{"latitude": 53.55, "longitude": 9.99}', []];
        yield 'numeric strings' => ['{"latitude": "53.55", "longitude": "-9.99"}', []];
        yield 'limits' => ['{"latitude": -90, "longitude": 180}', []];
        yield 'not finite' => ['{"latitude": 1e999, "longitude": -1e999}', ['latitude', 'longitude']];
        yield 'out of range' => ['{"latitude": 90.1, "longitude": 180.1}', ['latitude', 'longitude']];
        yield 'no number' => ['{"latitude": "north", "longitude": [1]}', ['latitude', 'longitude']];
    }
}
