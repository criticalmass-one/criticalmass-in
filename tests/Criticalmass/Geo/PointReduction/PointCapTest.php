<?php declare(strict_types=1);

namespace Tests\Criticalmass\Geo\PointReduction;

use App\Criticalmass\Geo\GpxService\GpxService;
use App\Criticalmass\Geo\PointReduction\PointCap;
use App\Criticalmass\RouteOverlay\CityRouteOverlayProvider;
use App\Enum\PolylineResolution;
use PHPUnit\Framework\TestCase;
use phpGPX\Models\Point;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

/**
 * Fund G11: RadialDistance begrenzt die Punktzahl nicht. Ein Zickzack-Track mit
 * Punkten im Abstand oberhalb der Toleranz ergab eine "grobe" Polylinie mit
 * Zehntausenden Punkten, die jeder anonyme Abruf des Routen-Overlays auslieferte.
 */
final class PointCapTest extends TestCase
{
    public function testShortListsStayUntouched(): void
    {
        self::assertSame([1, 2, 3], PointCap::cap([1, 2, 3], 10));
    }

    public function testLongListsAreThinnedKeepingBothEnds(): void
    {
        $points = range(0, 99_999);
        $capped = PointCap::cap($points, 1000);

        self::assertCount(1000, $capped);
        self::assertSame(0, $capped[0]);
        self::assertSame(99_999, $capped[999]);
        self::assertSame($capped, array_values(array_unique($capped)), 'Kein Punkt doppelt, Reihenfolge bleibt.');
    }

    /**
     * @return list<Point>
     */
    private static function zigzag(int $count): array
    {
        $points = [];

        for ($i = 0; $i < $count; ++$i) {
            // Je Punkt rund 150 m, weit ueber jeder Toleranz.
            $point = new Point(Point::TRACKPOINT);
            $point->latitude = 53.5 + ($i % 2) * 0.0014;
            $point->longitude = 10.0 + $i * 0.00001;
            $points[] = $point;
        }

        return $points;
    }

    public function testTheCoarsePolylineOfAZigzagTrackIsBounded(): void
    {
        $service = new GpxService(new ParameterBag());
        $polyline = $service->generatePolylineFromPoints(self::zigzag(30_000), PolylineResolution::COARSE);

        $decoded = @\Polyline::Decode($polyline);
        self::assertLessThanOrEqual(PolylineResolution::COARSE->maxPoints() * 2, \count($decoded));
    }

    public function testEveryResolutionHasACap(): void
    {
        foreach (PolylineResolution::cases() as $resolution) {
            self::assertGreaterThan(1, $resolution->maxPoints());
        }

        self::assertLessThan(PolylineResolution::MEDIUM->maxPoints(), PolylineResolution::COARSE->maxPoints());
    }

    public function testStoredOverlongPolylinesAreThinnedBeforeDelivery(): void
    {
        $pairs = array_map(static fn (Point $point): array => [$point->latitude, $point->longitude], self::zigzag(20_000));
        $long = @\Polyline::Encode($pairs);
        self::assertGreaterThan(20_000, \strlen($long));

        $bounded = CityRouteOverlayProvider::bounded($long);

        self::assertLessThanOrEqual(PolylineResolution::COARSE->maxPoints() * 2, \count(@\Polyline::Decode($bounded)));
        self::assertSame('abc', CityRouteOverlayProvider::bounded('abc'), 'Kurze Linien bleiben unveraendert.');
    }
}
