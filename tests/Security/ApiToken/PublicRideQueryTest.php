<?php declare(strict_types=1);

namespace Tests\Security\ApiToken;

use App\Security\ApiToken\PublicRideQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class PublicRideQueryTest extends TestCase
{
    private const string ROUTE = 'caldera_criticalmass_rest_ride_list';
    private const string BASE = 'centerLongitude=9.993&centerLatitude=53.551&radius=10&year=2026&month=12';

    private static function isPublic(string $query, string $method = 'GET', string $route = self::ROUTE): bool
    {
        $request = Request::create('/api/ride?' . $query, $method);
        $request->attributes->set('_route', $route);

        return PublicRideQuery::matches($request);
    }

    /** @return iterable<string, array{string}> */
    public static function allowed(): iterable
    {
        yield 'App, aktuelle Fassung' => [self::BASE . '&extended=true'];
        yield 'App, aeltere Fassung' => [self::BASE];
        yield 'andere Reihenfolge' => ['month=1&year=2027&radius=5&centerLatitude=53&centerLongitude=9'];
        yield 'groesster Umkreis' => [str_replace('radius=10', 'radius=20', self::BASE)];
        yield 'Umkreis mit Nachkommastelle' => [str_replace('radius=10', 'radius=0.5', self::BASE)];
        yield 'fuehrende Null' => [str_replace('month=12', 'month=06', self::BASE)];
        yield 'negativ und auf der Grenze' => ['centerLongitude=-180&centerLatitude=-90.0&radius=5&year=2026&month=1'];
        yield 'viele Nachkommastellen' => [str_replace('53.551', '53.551234567890123', self::BASE)];
        yield 'nahe am Nullmeridian' => [str_replace('9.993', '-5.1234e-05', self::BASE)];
        yield 'fruehestes Jahr' => [str_replace('year=2026', 'year=1990', self::BASE)];
        yield 'extended aus' => [self::BASE . '&extended=false'];
        yield 'kodierter Name' => [str_replace('year', '%79ear', self::BASE)];
    }

    #[DataProvider('allowed')]
    public function testTheAppQueryIsAllowed(string $query): void
    {
        self::assertTrue(self::isPublic($query));
        self::assertTrue(self::isPublic($query, 'HEAD'));
    }

    /** @return iterable<string, array{string}> */
    public static function refused(): iterable
    {
        yield 'nichts' => [''];

        foreach (['centerLongitude=9.993', 'centerLatitude=53.551', 'radius=10', 'year=2026', 'month=12'] as $parameter) {
            [$name, $value] = explode('=', $parameter);

            yield $name . ' fehlt' => [trim(str_replace(['&' . $parameter, $parameter], '', self::BASE), '&')];
            yield $name . ' leer' => [str_replace($parameter, $name . '=', self::BASE)];
            yield $name . ' ohne Gleichheitszeichen' => [str_replace($parameter, $name, self::BASE)];
            yield $name . ' als Liste' => [str_replace($parameter, $name . '[]=' . $value, self::BASE)];
            yield $name . ' als kodierte Liste' => [str_replace($parameter, $name . '%5B%5D=' . $value, self::BASE)];
            yield $name . ' doppelt' => [self::BASE . '&' . $parameter];
            yield $name . ' zusaetzlich als Liste' => [self::BASE . '&' . $parameter . '&' . $name . '[]=' . $value];
            yield $name . ' kein Wert' => [str_replace($parameter, $name . '=abc', self::BASE)];
            yield $name . ' mit Leerzeichen' => [str_replace($parameter, $name . '=%20' . $value, self::BASE)];
            yield $name . ' mit Zeilenumbruch' => [str_replace($parameter, $parameter . '%0A', self::BASE)];
            yield $name . ' hexadezimal' => [str_replace($parameter, $name . '=0x1', self::BASE)];
        }

        foreach (['size=10', 'page=0', 'from=0', 'day=1', 'citySlug=hamburg', 'regionSlug=hamburg', 'orderBy=id', 'orderDirection=asc', 'distanceOrderDirection=asc', 'startValue=1', 'rideType=tour', 'bbNorthLatitude=1', '_format=json', '_method=GET', 'Extended=true', 'foo'] as $extra) {
            yield 'zusaetzlich ' . $extra => [self::BASE . '&' . $extra];
        }

        yield 'Name mit Leerzeichen davor' => [str_replace('year', '%20year', self::BASE)];
        yield 'extended leer' => [self::BASE . '&extended='];
        yield 'extended doppelt' => [self::BASE . '&extended=true&extended=true'];
        yield 'extended als Liste' => [self::BASE . '&extended[]=true'];
        yield 'extended unbekannt' => [self::BASE . '&extended=foo'];
        yield 'Umkreis 0' => [str_replace('radius=10', 'radius=0', self::BASE)];
        yield 'Umkreis negativ' => [str_replace('radius=10', 'radius=-1', self::BASE)];
        yield 'Umkreis knapp zu gross' => [str_replace('radius=10', 'radius=20.0001', self::BASE)];
        yield 'Umkreis gross geschrieben' => [str_replace('radius=10', 'radius=2e3', self::BASE)];
        yield 'Umkreis unendlich' => [str_replace('radius=10', 'radius=INF', self::BASE)];
        yield 'Umkreis keine Zahl' => [str_replace('radius=10', 'radius=NAN', self::BASE)];
        yield 'Breite zu gross' => [str_replace('53.551', '90.1', self::BASE)];
        yield 'Laenge zu gross' => [str_replace('9.993', '180.1', self::BASE)];
        yield 'Monat 0' => [str_replace('month=12', 'month=0', self::BASE)];
        yield 'Monat 13' => [str_replace('month=12', 'month=13', self::BASE)];
        yield 'Jahr 0' => [str_replace('year=2026', 'year=0', self::BASE)];

        // Fuer diese Jahre wendet DataQuery keinen Zeitfilter an.
        foreach (['1', '8', '999', '1989', '02026'] as $year) {
            yield 'Jahr ' . $year => [str_replace('year=2026', 'year=' . $year, self::BASE)];
        }

        yield 'Jahr fuenfstellig' => [str_replace('year=2026', 'year=20260', self::BASE)];
    }

    #[DataProvider('refused')]
    public function testEverythingElseIsRefused(string $query): void
    {
        self::assertFalse(self::isPublic($query));
        self::assertFalse(self::isPublic($query, 'HEAD'));
    }

    public function testOnlyReadingTheRideListIsAllowed(): void
    {
        foreach (['POST', 'PUT', 'DELETE', 'OPTIONS', 'TRACE'] as $method) {
            self::assertFalse(self::isPublic(self::BASE, $method), $method);
        }

        self::assertFalse(self::isPublic(self::BASE, 'GET', 'caldera_criticalmass_rest_city_list'));
        self::assertFalse(PublicRideQuery::matches(Request::create('/api/ride?' . self::BASE)), 'ohne Route');
    }
}
