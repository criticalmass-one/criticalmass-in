<?php declare(strict_types=1);

namespace Tests\Repository;

use App\Entity\City;
use App\Entity\Location;
use App\Repository\CityRepository;
use App\Repository\RideRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Die Umkreissuchen muessen die Indizes aus Version20261229210000 wirklich benutzen
 * (Issue #1141). Gezaehlt werden die Indexzugriffe der echten Repository-Methoden:
 * Weicht der Ausdruck in der Abfrage vom Index ab, bleibt der Zaehler stehen.
 */
final class GeographyIndexTest extends KernelTestCase
{
    private Connection $connection;
    private City $hamburg;

    protected function setUp(): void
    {
        self::bootKernel();

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->connection = $entityManager->getConnection();

        $city = $entityManager->getRepository(City::class)->findOneBy(['city' => 'Hamburg']);
        self::assertInstanceOf(City::class, $city);
        $this->hamburg = $city;

        // Schema, Einstellung und Indizes verschwinden mit dem Rollback.
        $this->connection->beginTransaction();
        // Die Testdaten sind so wenige, dass sonst immer die ganze Tabelle gelesen wird.
        $this->connection->executeStatement('SET LOCAL enable_seqscan = off');
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();

        parent::tearDown();
    }

    public function testNearCitiesUseTheIndexAndFindTheSame(): void
    {
        $search = fn (): array => array_map(
            static fn (City $city): ?int => $city->getId(),
            static::getContainer()->get(CityRepository::class)->findNearCities($this->hamburg, 15, 500.0),
        );

        $this->assertIndexIsUsed('city_coordinates_geography_gist', $search);
    }

    public function testRidesForLocationUseTheIndexAndFindTheSame(): void
    {
        $location = (new Location())
            ->setCity($this->hamburg)
            ->setTitle('Indextest')
            ->setLatitude($this->hamburg->getLatitude())
            ->setLongitude($this->hamburg->getLongitude());

        $search = static fn (): array => array_map(
            static fn ($ride): ?int => $ride->getId(),
            static::getContainer()->get(RideRepository::class)->findRidesForLocation($location, 20000.0),
        );

        $this->assertIndexIsUsed('ride_coordinates_geography_gist', $search);
    }

    /** @param \Closure(): list<int|null> $search */
    private function assertIndexIsUsed(string $index, \Closure $search): void
    {
        // Eine migrierte Datenbank hat die Indizes schon, eine per schema:create angelegte nicht.
        $this->connection->executeStatement('DROP INDEX IF EXISTS city_coordinates_geography_gist, ride_coordinates_geography_gist');

        $before = $search();
        self::assertNotEmpty($before, 'Ohne Treffer sagt der Vergleich nichts.');

        $this->migrate();
        self::assertSame(0, $this->scans($index));

        self::assertSame($before, $search());
        self::assertGreaterThan(0, $this->scans($index), sprintf('Die Abfrage geht an %s vorbei.', $index));
    }

    private function scans(string $index): int
    {
        return (int) $this->connection->fetchOne('SELECT pg_stat_get_xact_numscans(CAST(:index AS regclass))', ['index' => $index]);
    }

    private function migrate(): void
    {
        require_once \dirname(__DIR__, 2) . '/migrations/Version20261229210000.php';

        // Ueber den Namen, weil migrations/ nicht im Autoloader steht.
        $class = 'DoctrineMigrations\\Version20261229210000';
        $migration = new $class($this->connection, new NullLogger());
        self::assertInstanceOf(AbstractMigration::class, $migration);
        $migration->up(new Schema());

        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement());
        }
    }
}
