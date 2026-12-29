<?php declare(strict_types=1);

namespace Tests\Repository;

use App\Entity\City;
use App\Entity\CitySlug;
use App\Entity\Ride;
use App\Repository\CityRepository;
use App\Repository\RideRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Tests\Support\SitemapDataTrait;

/**
 * Die schlanken Abfragen der Sitemap: nur sichtbare Staedte und aktive Touren,
 * Hauptslug, Zeiten in UTC. Transaktions-isoliert.
 */
final class SitemapRowsTest extends KernelTestCase
{
    use SitemapDataTrait;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em()->getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $connection = $this->em()->getConnection();

        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        }

        parent::tearDown();
    }

    protected function em(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }

    /** @return array<string, array{citySlug: ?string, lastmod: ?\DateTime}> */
    private function cityRows(): array
    {
        /** @var CityRepository $repository */
        $repository = $this->em()->getRepository(City::class);
        $rows = [];

        foreach ($repository->findSitemapRows() as $row) {
            $rows[(string) $row['citySlug']] = $row;
        }

        return $rows;
    }

    /** @return list<array{citySlug: ?string, rideSlug: ?string, dateTime: \DateTime, lastmod: ?\DateTime}> */
    private function rideRows(string $citySlug): array
    {
        /** @var RideRepository $repository */
        $repository = $this->em()->getRepository(Ride::class);
        $rows = [];

        foreach ($repository->findSitemapRows() as $row) {
            if ($row['citySlug'] === $citySlug) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    public function testFixtureCitiesAndRidesAreListed(): void
    {
        self::assertArrayHasKey('hamburg', $this->cityRows());

        $rides = $this->rideRows('hamburg');

        self::assertNotEmpty($rides);
        self::assertInstanceOf(\DateTime::class, $rides[0]['dateTime']);
        self::assertSame('UTC', $rides[0]['dateTime']->getTimezone()->getName());
    }

    public function testTimesComeBackInUtc(): void
    {
        $city = $this->createSitemapCity('Sitemapstadt', 'sitemapstadt');
        $ride = $this->createSitemapRide($city, '2031-03-28 23:30:00');
        $this->setRideColumns($ride, ['updatedat' => '2031-04-01 12:34:56']);

        $rows = $this->rideRows('sitemapstadt');

        self::assertCount(1, $rows);
        self::assertNull($rows[0]['rideSlug']);
        self::assertSame('2031-03-28T23:30:00+00:00', $rows[0]['dateTime']->format('c'));
        self::assertSame('2031-04-01T12:34:56+00:00', $rows[0]['lastmod']?->format('c'));
    }

    public function testLastmodFallsBackFromUpdatedToCreatedToNothing(): void
    {
        $city = $this->createSitemapCity('Sitemapstadt', 'sitemapstadt');
        $updated = $this->createSitemapRide($city, '2031-01-01 18:00:00', 'updated');
        $created = $this->createSitemapRide($city, '2031-01-02 18:00:00', 'created');
        $neither = $this->createSitemapRide($city, '2031-01-03 18:00:00', 'neither');

        $this->setRideColumns($updated, ['createdat' => '2030-01-01 00:00:00', 'updatedat' => '2030-06-01 00:00:00']);
        $this->setRideColumns($created, ['createdat' => '2030-02-01 00:00:00', 'updatedat' => null]);
        $this->setRideColumns($neither, ['createdat' => null, 'updatedat' => null]);
        $this->setCityColumns($city, ['createdat' => '2029-05-05 05:05:05', 'updatedat' => null]);

        $lastmod = [];
        foreach ($this->rideRows('sitemapstadt') as $row) {
            $lastmod[$row['rideSlug']] = $row['lastmod']?->format('Y-m-d');
        }

        self::assertSame(['updated' => '2030-06-01', 'created' => '2030-02-01', 'neither' => null], $lastmod);
        self::assertSame('2029-05-05T05:05:05+00:00', $this->cityRows()['sitemapstadt']['lastmod']?->format('c'));

        $this->setCityColumns($city, ['updatedat' => '2030-07-07 07:07:07']);
        self::assertSame('2030-07-07', $this->cityRows()['sitemapstadt']['lastmod']?->format('Y-m-d'));

        $this->setCityColumns($city, ['createdat' => null, 'updatedat' => null]);
        self::assertNull($this->cityRows()['sitemapstadt']['lastmod']);
    }

    public function testDisabledRidesAreMissing(): void
    {
        $city = $this->createSitemapCity('Sitemapstadt', 'sitemapstadt');
        $this->createSitemapRide($city, '2031-01-01 18:00:00', 'aktiv');
        $this->createSitemapRide($city, '2031-01-02 18:00:00', 'abgesagt', false);

        self::assertSame(['aktiv'], array_column($this->rideRows('sitemapstadt'), 'rideSlug'));
    }

    public function testDisabledCitiesAreMissingWithTheirRides(): void
    {
        $city = $this->createSitemapCity('Abgeschaltet', 'abgeschaltet', false);
        $this->createSitemapRide($city, '2031-01-01 18:00:00');

        self::assertArrayNotHasKey('abgeschaltet', $this->cityRows());
        self::assertSame([], $this->rideRows('abgeschaltet'));
    }

    /** City::isEnabled() liest NULL als eingeschaltet, die Seite ist also erreichbar. */
    public function testCitiesWithoutAnEnabledValueCountAsVisible(): void
    {
        $city = $this->createSitemapCity('Ohne Angabe', 'ohne-angabe');
        $this->createSitemapRide($city, '2031-01-01 18:00:00');
        $this->setCityEnabledToNull($city);

        self::assertArrayHasKey('ohne-angabe', $this->cityRows());
        self::assertCount(1, $this->rideRows('ohne-angabe'));
    }

    public function testBlockedCitiesAreMissingWithTheirRides(): void
    {
        $city = $this->createSitemapCity('Gesperrt', 'gesperrt');
        $this->createSitemapRide($city, '2031-01-01 18:00:00');

        self::assertArrayHasKey('gesperrt', $this->cityRows());

        $this->blockSitemapCity($city);

        self::assertArrayNotHasKey('gesperrt', $this->cityRows());
        self::assertSame([], $this->rideRows('gesperrt'));
    }

    public function testOnlyTheMainSlugIsUsed(): void
    {
        $city = $this->createSitemapCity('Zweinamen', 'zweinamen');
        $second = (new CitySlug())->setSlug('zweinamen-alt');
        $city->addSlug($second);
        $second->setCity($city);
        $this->em()->persist($second);
        $this->em()->flush();
        $this->createSitemapRide($city, '2031-01-01 18:00:00');

        $cities = $this->cityRows();

        self::assertArrayHasKey('zweinamen', $cities);
        self::assertArrayNotHasKey('zweinamen-alt', $cities);
        self::assertCount(1, $this->rideRows('zweinamen'));
        self::assertSame([], $this->rideRows('zweinamen-alt'));
    }

    /** Die Tourseite kann eine Tour ohne Datum nicht darstellen, auch nicht mit Slug. */
    public function testRidesWithoutDateAreMissing(): void
    {
        $city = $this->createSitemapCity('Sitemapstadt', 'sitemapstadt');
        $withoutSlug = $this->createSitemapRide($city, '2031-01-01 18:00:00');
        $withSlug = $this->createSitemapRide($city, '2031-01-02 18:00:00', 'ohne-datum');
        $this->createSitemapRide($city, '2031-01-03 18:00:00', 'mit-datum');
        $this->setRideColumns($withoutSlug, ['datetime' => null]);
        $this->setRideColumns($withSlug, ['datetime' => null]);

        self::assertSame(['mit-datum'], array_column($this->rideRows('sitemapstadt'), 'rideSlug'));
    }
}
