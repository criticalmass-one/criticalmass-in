<?php declare(strict_types=1);

namespace Tests\Controller\Api\Query;

use App\Entity\City;
use App\Entity\Ride;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Security\ApiToken\AbstractApiTokenTestCase;

/**
 * Die Umkreisabfrage, die Karten-Apps ohne Token stellen: Welche Touren sie liefert,
 * haelt dieser Test an den Raendern fest. Sie rechnet mit latitude und longitude auf
 * einer Kugel von 6371 km. Eine Umstellung auf coordinates und geography (#1141)
 * verlore Touren ohne Treffpunkt (0/0) und solche knapp innerhalb des Umkreises.
 */
final class RadiusQueryContractTest extends AbstractApiTokenTestCase
{
    /** @return iterable<string, array{float, float, list<string>}> */
    public static function centers(): iterable
    {
        yield 'ohne Treffpunkt auf 0/0' => [0.0, 0.0, ['null-null', 'aequator']];
        yield 'westlich der Datumsgrenze' => [-17.0, 179.99, ['datumsgrenze-west', 'datumsgrenze-ost']];
        yield 'oestlich der Datumsgrenze' => [-17.0, -179.99, ['datumsgrenze-west', 'datumsgrenze-ost']];
        // Auf der Kugel 19,97 km, auf dem Ellipsoid 20,03 km.
        yield 'knapp innerhalb und Monatsgrenzen' => [53.0, 10.0, ['mitte', 'rand', 'monatsanfang', 'monatsende']];
    }

    /** @param list<string> $expected */
    #[DataProvider('centers')]
    public function testRidesInTheRadius(float $latitude, float $longitude, array $expected): void
    {
        $this->addRides();

        foreach ([false, true] as $extended) {
            $this->client->request('GET', sprintf(
                '/api/ride?centerLatitude=%F&centerLongitude=%F&radius=20&year=2032&month=2%s',
                $latitude,
                $longitude,
                $extended ? '&extended=true' : '',
            ));

            self::assertResponseIsSuccessful();
            $titles = array_column(json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR), 'title');

            self::assertEqualsCanonicalizing($expected, $titles);
        }
    }

    private function addRides(): void
    {
        $city = $this->em()->getRepository(City::class)->findOneBy(['city' => 'Hamburg']);
        self::assertInstanceOf(City::class, $city);

        $rides = [
            ['null-null', 0.0, 0.0, '2032-02-27 18:00:00'],
            ['aequator', 0.0, 0.1, '2032-02-27 18:00:00'],
            ['ohne-koordinaten', null, null, '2032-02-27 18:00:00'],
            ['datumsgrenze-west', -17.0, 179.95, '2032-02-27 18:00:00'],
            ['datumsgrenze-ost', -17.0, -179.95, '2032-02-27 18:00:00'],
            ['mitte', 53.0, 10.0, '2032-02-27 18:00:00'],
            ['rand', 53.0, 10.2984, '2032-02-27 18:00:00'],
            ['ausserhalb', 53.0, 10.3, '2032-02-27 18:00:00'],
            ['monatsanfang', 53.0, 10.0, '2032-02-01 00:00:00'],
            ['monatsende', 53.0, 10.0, '2032-02-29 23:59:59'],
            ['vormonat', 53.0, 10.0, '2032-01-31 23:59:59'],
            ['folgemonat', 53.0, 10.0, '2032-03-01 00:00:00'],
        ];

        foreach ($rides as [$title, $latitude, $longitude, $dateTime]) {
            $ride = (new Ride())
                ->setCity($city)
                ->setTitle($title)
                ->setSlug('umkreis-' . $title)
                ->setDateTime(new \DateTime($dateTime, new \DateTimeZone('UTC')));

            if (null !== $latitude && null !== $longitude) {
                $ride->setLatitude($latitude)->setLongitude($longitude);
            }

            $this->em()->persist($ride);
        }

        $this->em()->flush();
        // Eine neue Tour steht von sich aus auf 0/0, null gibt es nur im Bestand.
        $this->connection()->executeStatement("UPDATE ride SET latitude = NULL, longitude = NULL WHERE slug = 'umkreis-ohne-koordinaten'");
    }
}
