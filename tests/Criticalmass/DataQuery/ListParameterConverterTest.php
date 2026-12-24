<?php declare(strict_types=1);

namespace Tests\Criticalmass\DataQuery;

use App\Criticalmass\DataQuery\ListParameterConverter;
use App\Entity\City;
use App\Entity\Photo;
use App\Entity\Post;
use App\Entity\Ride;
use App\Entity\Track;
use App\Security\ApiToken\ApiGrant;
use MalteHuebner\DataQueryBundle\Exception\InvalidParameterValueException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class ListParameterConverterTest extends TestCase
{
    /** @return iterable<string, array{string, class-string, string}> */
    public static function sizeProvider(): iterable
    {
        yield 'small size stays' => ['size=5', Track::class, '5'];
        yield 'tracks' => ['size=10000', Track::class, '500'];
        yield 'photos' => ['size=501', Photo::class, '500'];
        yield 'posts' => ['size=500', Post::class, '500'];
        yield 'explore map' => ['size=5000', City::class, '2000'];
        yield 'activity' => ['size=1000', City::class, '1000'];
        yield 'ride-generator, rides of a city' => ['citySlug=hamburg&size=10000', Ride::class, '1000'];
        yield 'ride-generator, rides of a month' => ['year=2026&month=12&size=500&extended=true', Ride::class, '500'];
        yield 'weather-fetcher' => ['year=2026&month=06&day=05&size=250&extended=1', Ride::class, '250'];
        yield 'extended rides' => ['size=1000&extended=true', Ride::class, '500'];
        yield 'beyond int' => ['size=99999999999999999999', City::class, '2000'];
        yield 'zero is left to the bundle' => ['size=0', City::class, '0'];
        yield 'negative is left to the bundle' => ['size=-1', City::class, '-1'];
        yield 'text is left to the bundle' => ['size=abc', City::class, 'abc'];
    }

    /** @param class-string $fqcn */
    #[DataProvider('sizeProvider')]
    public function testSizeIsLimited(string $query, string $fqcn, string $expected): void
    {
        self::assertSame($expected, ListParameterConverter::convert(Request::create('/api/x?' . $query), $fqcn)->get('size'));
    }

    /** @return iterable<string, array{string, class-string, string}> */
    public static function grantedSizeProvider(): iterable
    {
        yield 'rides' => ['size=5000', Ride::class, '5000'];
        yield 'rides, capped' => ['size=10001', Ride::class, '10000'];
        yield 'extended rides' => ['size=5000&extended=true', Ride::class, '5000'];
        yield 'extended rides, capped' => ['size=10000&extended=1', Ride::class, '5000'];
        yield 'cities' => ['size=20000', City::class, '10000'];
        yield 'extended only matters for rides' => ['size=20000&extended=true', City::class, '10000'];
        yield 'tracks' => ['size=20000', Track::class, '10000'];
        yield 'beyond int' => ['size=99999999999999999999', Photo::class, '10000'];
    }

    /** @param class-string $fqcn */
    #[DataProvider('grantedSizeProvider')]
    public function testAVerifiedTokenRaisesTheLimit(string $query, string $fqcn, string $expected): void
    {
        $request = Request::create('/api/x?' . $query);
        ApiGrant::grant($request);

        self::assertSame($expected, ListParameterConverter::convert($request, $fqcn)->get('size'));
    }

    public function testNothingInTheRequestItselfRaisesTheLimit(): void
    {
        $request = Request::create('/api/x?size=20000&_api_granted=1', 'GET', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer cm_x', 'HTTP_X_CRITICALMASS_TOKEN' => 'x']);

        self::assertSame('1000', ListParameterConverter::convert($request, Ride::class)->get('size'));
    }

    public function testWithoutSizeNoneIsAdded(): void
    {
        self::assertFalse(ListParameterConverter::convert(Request::create('/api/ride'), Ride::class)->has('size'));
    }

    /** @return iterable<string, array{string}> */
    public static function outOfRangeProvider(): iterable
    {
        yield 'page' => ['page=9223372036854775807'];
        yield 'page beyond int' => ['page=99999999999999999999'];
        yield 'from' => ['from=9223372036854775807'];
        yield 'year' => ['year=99999'];
        yield 'month' => ['month=99999999999999999999'];
        yield 'day' => ['day=99999999999999999999'];
        yield 'fromDateTime' => ['fromDateTime=9223372036854775807'];
        yield 'untilDateTime' => ['untilDateTime=-9223372036854775807'];
        yield 'size' => ['size=-99999999999999999999'];
    }

    #[DataProvider('outOfRangeProvider')]
    public function testNumbersOutOfRangeAreABadRequest(string $query): void
    {
        try {
            ListParameterConverter::convert(Request::create('/api/ride?' . $query), Ride::class);
            self::fail('An exception was expected.');
        } catch (InvalidParameterValueException $exception) {
            self::assertSame(400, $exception->getStatusCode());
        }
    }

    public function testUsualValuesPassUnchanged(): void
    {
        $query = ['year' => '2026', 'month' => '06', 'day' => '05', 'page' => '0', 'from' => '20', 'fromDateTime' => '-100', 'untilDateTime' => '1767225600', 'citySlug' => 'hamburg'];

        self::assertSame($query, ListParameterConverter::convert(Request::create('/api/ride', 'GET', $query), Ride::class)->getList());
    }
}
