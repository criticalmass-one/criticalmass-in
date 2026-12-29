<?php declare(strict_types=1);

namespace Tests\DQL;

use App\Entity\Ride;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The custom DQL functions are registered in config/packages/doctrine.yaml; this
 * checks they parse and translate to the expected SQL (no query is executed).
 * The SQL differs per platform: the CI and production run PostgreSQL, the code
 * also still supports MySQL/MariaDB.
 */
final class DqlFunctionsTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
    }

    private function isPostgreSql(): bool
    {
        return $this->entityManager->getConnection()->getDatabasePlatform() instanceof PostgreSQLPlatform;
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string}>
     */
    public static function dateFunctions(): iterable
    {
        yield 'YEAR' => ['YEAR', 'YEAR\(\w+\.dateTime\)', 'EXTRACT\(YEAR FROM \w+\.dateTime\)'];
        yield 'MONTH' => ['MONTH', 'MONTH\(\w+\.dateTime\)', 'EXTRACT\(MONTH FROM \w+\.dateTime\)'];
        yield 'DAY' => ['DAY', 'DAY\(\w+\.dateTime\)', 'EXTRACT\(DAY FROM \w+\.dateTime\)'];
        yield 'DATE' => ['DATE', 'DATE\(\w+\.dateTime\)', 'CAST\(\w+\.dateTime AS DATE\)'];
        // MySQL zählt ab Sonntag = 1, PostgreSQL ab Sonntag = 0 — daher + 1.
        yield 'DAYOFWEEK' => ['DAYOFWEEK', 'DAYOFWEEK\(\w+\.dateTime\)', '\(EXTRACT\(DOW FROM \w+\.dateTime\) \+ 1\)'];
    }

    #[Test]
    #[DataProvider('dateFunctions')]
    public function dateFunctionsWrapTheColumn(string $dqlFunction, string $mysql, string $postgreSql): void
    {
        $sql = $this->entityManager
            ->createQuery(sprintf('SELECT %s(r.dateTime) AS v FROM %s r', $dqlFunction, Ride::class))
            ->getSQL();

        self::assertMatchesRegularExpression(sprintf('/SELECT %s AS/', $this->isPostgreSql() ? $postgreSql : $mysql), $sql);
    }

    #[Test]
    public function dateFunctionsCanBeUsedInWhereClausesWithParameters(): void
    {
        $sql = $this->entityManager
            ->createQuery(sprintf('SELECT r FROM %s r WHERE YEAR(r.dateTime) = :year AND MONTH(r.dateTime) = :month', Ride::class))
            ->getSQL();

        if ($this->isPostgreSql()) {
            self::assertMatchesRegularExpression('/WHERE EXTRACT\(YEAR FROM \w+\.dateTime\) = \? AND EXTRACT\(MONTH FROM \w+\.dateTime\) = \?/', $sql);
        } else {
            self::assertStringContainsString('WHERE YEAR(', $sql);
            self::assertStringContainsString(' AND MONTH(', $sql);
        }
    }

    #[Test]
    public function randOrdersRandomly(): void
    {
        $sql = $this->entityManager
            ->createQuery(sprintf('SELECT r FROM %s r ORDER BY RAND()', Ride::class))
            ->getSQL();

        self::assertStringEndsWith($this->isPostgreSql() ? 'ORDER BY RANDOM() ASC' : 'ORDER BY RAND() ASC', $sql);
    }

    #[Test]
    public function dateFunctionsRequireExactlyOneArgument(): void
    {
        $this->expectException(\Doctrine\ORM\Query\QueryException::class);

        $this->entityManager->createQuery(sprintf('SELECT YEAR(r.dateTime, r.createdAt) FROM %s r', Ride::class))->getSQL();
    }
}
