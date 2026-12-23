<?php declare(strict_types=1);

namespace Tests\Criticalmass\RideRoute;

use App\Criticalmass\PlannedRoute\PlannedRouteGpxWriter;
use App\Criticalmass\PlannedRoute\RouteGeometry;
use App\Criticalmass\PlannedRoute\RoutePoint;
use App\Criticalmass\RideRoute\RideRouteGpx;
use App\Entity\City;
use App\Entity\CitySlug;
use App\Entity\Ride;
use App\Entity\RideRoute;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RideRouteGpxTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function names(): iterable
    {
        yield 'kurz: mit beiden Punkten' => ['Hamburg', '2027-01-08 18:00', 'Europe/Berlin', '08.01. Hamburg'];
        yield 'genau 15 Zeichen ohne den zweiten Punkt' => ['Stuttgart', '2027-01-08 18:00', 'Europe/Berlin', '08.01 Stuttgart'];
        yield 'lang: hart gekürzt, das Datum bleibt' => ['Sankt Augustin', '2026-12-25 18:00', 'Europe/Berlin', '25.12 Sankt Aug'];
        yield 'Umlaute zählen als ein Zeichen' => ['Lüneburg', '2027-03-26 18:00', 'Europe/Berlin', '26.03. Lüneburg'];
        yield 'Ortstag, nicht UTC-Tag' => ['New York', '2026-12-26 00:00', 'America/New_York', '25.12. New York'];
        yield 'unbekannte Zeitzone: UTC' => ['Hamburg', '2027-01-08 23:30', 'Nirgendwo/Ort', '08.01. Hamburg'];
    }

    #[DataProvider('names')]
    public function testTheNameStartsWithTheDayAndFitsADevice(string $city, string $utc, string $timezone, string $expected): void
    {
        $name = RideRouteGpx::name($this->ride($city, $utc, $timezone));

        $this->assertSame($expected, $name);
        $this->assertLessThanOrEqual(RideRouteGpx::MAX_NAME_LENGTH, mb_strlen($name));
    }

    public function testARideWithoutDateIsNamedAfterItsCity(): void
    {
        $ride = $this->ride('Villingen-Schwenningen', '2027-01-08 18:00', 'Europe/Berlin')->setDateTime(null);

        $this->assertSame('Villingen-Schwe', RideRouteGpx::name($ride));
    }

    public function testTheFilenameIsCityAndLocalDay(): void
    {
        $this->assertSame('new-york-2026-12-25.gpx', RideRouteGpx::filename($this->ride('New York', '2026-12-26 00:00', 'America/New_York', 'New York')));
        $this->assertSame('hamburg-2027-01-08.gpx', RideRouteGpx::filename($this->ride('Hamburg', '2027-01-08 18:00', 'Europe/Berlin', 'hamburg')));
        $this->assertSame('2027-01-08.gpx', RideRouteGpx::filename($this->ride('Hamburg', '2027-01-08 18:00', 'Europe/Berlin', '../..')));
    }

    public function testItWritesTheRouteAsOneTrackWithoutTime(): void
    {
        $points = [];

        for ($i = 0; $i < 40; ++$i) {
            $points[] = new RoutePoint(53.55 + $i * 0.001, 9.99, 10.0 + $i);
        }

        $ride = $this->ride('Stuttgart', '2027-01-08 18:00', 'Europe/Berlin');
        $rideRoute = (new RideRoute())
            ->setRide($ride)
            ->setPolyline(RouteGeometry::encodePolyline($points))
            ->setElevations(RouteGeometry::elevations($points));

        $xml = (new RideRouteGpx(new PlannedRouteGpxWriter()))->write($ride, $rideRoute);

        $document = new \DOMDocument();
        $this->assertTrue($document->loadXML($xml));
        $this->assertSame('criticalmass.in', $document->documentElement->getAttribute('creator'));
        $this->assertCount(1, $document->getElementsByTagName('trk'));
        $this->assertCount(40, $document->getElementsByTagName('trkpt'));
        $this->assertCount(40, $document->getElementsByTagName('ele'));
        $this->assertCount(0, $document->getElementsByTagName('time'));

        foreach ($document->getElementsByTagName('name') as $name) {
            $this->assertSame('08.01 Stuttgart', $name->textContent);
        }
    }

    private function ride(string $cityName, string $utc, string $timezone, ?string $slug = null): Ride
    {
        $city = (new City())->setCity($cityName)->setTimezone($timezone);

        if (null !== $slug) {
            $city->setMainSlug(new CitySlug($slug));
        }

        return (new Ride())
            ->setCity($city)
            ->setDateTime(new \DateTime($utc, new \DateTimeZone('UTC')));
    }
}
