<?php declare(strict_types=1);

namespace Tests\Mcp;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\ORM\Tools\SchemaTool;
use Psr\Log\NullLogger;

/**
 * Die CI legt das Schema aus den Entities an, die Produktion aus der Migration.
 * Beide muessen dasselbe ergeben.
 */
final class McpWriteLogMigrationTest extends AbstractMcpTestCase
{
    public function testMigrationMatchesTheMapping(): void
    {
        require_once \dirname(__DIR__, 2) . '/migrations/Version20261224101500.php';

        // Ueber den Namen, weil migrations/ nicht im Autoloader steht.
        $class = 'DoctrineMigrations\\Version20261224101500';
        $migration = new $class($this->em()->getConnection(), new NullLogger());
        self::assertInstanceOf(AbstractMigration::class, $migration);

        $migration->down(new Schema());
        $migration->up(new Schema());

        foreach ($migration->getSql() as $query) {
            $this->em()->getConnection()->executeStatement($query->getStatement());
        }

        $differences = array_filter(
            (new SchemaTool($this->em()))->getUpdateSchemaSql($this->em()->getMetadataFactory()->getAllMetadata()),
            static fn (string $sql): bool => str_contains(strtolower($sql), 'mcp_'),
        );

        self::assertSame([], array_values($differences));
    }
}
