<?php declare(strict_types=1);

namespace Tests\Security\ApiToken;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\ORM\Tools\SchemaTool;
use Psr\Log\NullLogger;

/**
 * Die CI legt das Schema aus den Entities an, die Produktion aus der Migration.
 * Beide muessen dasselbe ergeben.
 */
final class ApiTokenMigrationTest extends AbstractApiTokenTestCase
{
    public function testMigrationMatchesTheMapping(): void
    {
        require_once \dirname(__DIR__, 3) . '/migrations/Version20261219180000.php';

        // Ueber den Namen, weil migrations/ nicht im Autoloader steht.
        $class = 'DoctrineMigrations\\Version20261219180000';
        $migration = new $class($this->connection(), new NullLogger());
        self::assertInstanceOf(AbstractMigration::class, $migration);

        $migration->down(new Schema());
        $migration->up(new Schema());

        foreach ($migration->getSql() as $query) {
            $this->connection()->executeStatement($query->getStatement());
        }

        $differences = array_filter(
            (new SchemaTool($this->em()))->getUpdateSchemaSql($this->em()->getMetadataFactory()->getAllMetadata()),
            static fn (string $sql): bool => str_contains(strtolower($sql), 'api_'),
        );

        self::assertSame([], array_values($differences));
    }
}
