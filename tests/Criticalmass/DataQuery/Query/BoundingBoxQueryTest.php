<?php declare(strict_types=1);

namespace Tests\Criticalmass\DataQuery\Query;

use App\Criticalmass\DataQuery\Query\BoundingBoxQuery;
use App\Entity\City;
use App\Entity\Post;
use App\Entity\Ride;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Der Vorfilter ueber coordinates (#1141) darf am Ergebnis nichts aendern: Verglichen wird
 * mit den blossen Spaltenvergleichen, die der Kartenausschnitt vorher allein benutzte.
 */
final class BoundingBoxQueryTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->connection = $this->entityManager->getConnection();
        $this->connection->beginTransaction();
        $this->addRides();
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();

        parent::tearDown();
    }

    /** @return iterable<string, array{array{float, float, float, float}, list<string>, bool}> Nord, Sued, Ost, West */
    public static function boxes(): iterable
    {
        yield 'Punkte auf dem Rand gehoeren dazu' => [[-20.0, -21.0, 31.0, 30.0], ['ecke-nordwest', 'ecke-suedost', 'mitte', 'krumm'], true];
        yield 'Ausschnitt ohne Ausdehnung' => [[-20.5, -20.5, 30.5, 30.5], ['mitte'], true];
        yield 'mehr als acht Nachkommastellen' => [[-20.123456789, -20.123456789, 30.987654321, 30.987654321], ['krumm'], true];
        yield 'um 0/0' => [[0.5, -0.5, 0.5, -0.5], ['null-null', 'null-breite'], false];
        yield 'am Aequator' => [[0.0, -0.5, 100.0, 99.0], ['aequator'], false];
        yield 'am Nullmeridian' => [[-39.0, -41.0, 0.1, 0.0], ['nullmeridian'], false];
        yield 'an der Datumsgrenze' => [[-29.0, -31.0, 180.0, 179.0], ['datumsgrenze'], true];
        yield 'West oestlich von Ost' => [[-29.0, -31.0, -179.0, 179.0], [], true];
    }

    /**
     * @param array{float, float, float, float} $box
     * @param list<string> $expected
     */
    #[DataProvider('boxes')]
    public function testFindsTheSameAsTheColumnComparison(array $box, array $expected, bool $spatial): void
    {
        [$north, $south, $east, $west] = $box;

        $before = $this->connection->fetchFirstColumn(
            "SELECT title FROM ride WHERE latitude BETWEEN :south AND :north AND longitude BETWEEN :west AND :east AND slug LIKE 'ausschnitt-%'",
            ['south' => $south, 'north' => $north, 'west' => $west, 'east' => $east],
        );
        self::assertEqualsCanonicalizing($expected, $before);

        $builder = $this->entityManager->createQueryBuilder()->select('r.title')->from(Ride::class, 'r');
        $this->box($box)->createOrmQuery($builder);
        self::assertSame($spatial, str_contains($builder->getDQL(), 'ST_Intersects'));

        $builder->andWhere("r.slug LIKE 'ausschnitt-%'");
        self::assertEqualsCanonicalizing($before, $builder->getQuery()->getSingleColumnResult());
    }

    public function testUsesTheSpatialIndex(): void
    {
        // Bei so wenigen Testdaten liest PostgreSQL sonst immer die ganze Tabelle.
        $this->connection->executeStatement('SET LOCAL enable_seqscan = off');
        $scans = fn (): int => (int) $this->connection->fetchOne("SELECT pg_stat_get_xact_numscans('ride_coordinates_gist'::regclass)");
        $before = $scans();

        $builder = $this->entityManager->createQueryBuilder()->select('r.title')->from(Ride::class, 'r');
        self::assertContains('mitte', $this->box([-20.0, -21.0, 31.0, 30.0])->createOrmQuery($builder)->getQuery()->getSingleColumnResult());

        self::assertGreaterThan($before, $scans());
    }

    public function testEntitiesWithoutGeometryKeepTheColumnComparison(): void
    {
        $builder = $this->entityManager->createQueryBuilder()->select('p.id')->from(Post::class, 'p');
        $this->box([54.0, 53.0, 10.0, 9.0])->createOrmQuery($builder);

        self::assertStringNotContainsString('ST_Intersects', $builder->getDQL());
        $builder->getQuery()->getSingleColumnResult();
    }

    /** @param array{float, float, float, float} $box */
    private function box(array $box): BoundingBoxQuery
    {
        return (new BoundingBoxQuery())
            ->setNorthLatitude($box[0])
            ->setSouthLatitude($box[1])
            ->setEastLongitude($box[2])
            ->setWestLongitude($box[3]);
    }

    private function addRides(): void
    {
        $city = $this->entityManager->getRepository(City::class)->findOneBy(['city' => 'Hamburg']);
        self::assertInstanceOf(City::class, $city);

        $rides = [
            ['ecke-nordwest', -20.0, 30.0],
            ['ecke-suedost', -21.0, 31.0],
            ['mitte', -20.5, 30.5],
            ['krumm', -20.123456789, 30.987654321],
            ['ausserhalb', -20.0, 31.0001],
            ['null-null', 0.0, 0.0],
            ['null-breite', 0.0, 0.3],
            ['aequator', 0.0, 99.5],
            ['nullmeridian', -40.0, 0.0],
            ['datumsgrenze', -30.0, 180.0],
            ['ohne-koordinaten', -20.5, 30.5],
        ];

        foreach ($rides as [$title, $latitude, $longitude]) {
            $this->entityManager->persist((new Ride())
                ->setCity($city)
                ->setTitle($title)
                ->setSlug('ausschnitt-' . $title)
                ->setDateTime(new \DateTime('2032-02-27 18:00:00', new \DateTimeZone('UTC')))
                ->setLatitude($latitude)
                ->setLongitude($longitude));
        }

        $this->entityManager->flush();
        $this->connection->executeStatement("UPDATE ride SET latitude = NULL, longitude = NULL, coordinates = NULL WHERE slug = 'ausschnitt-ohne-koordinaten'");
    }
}
