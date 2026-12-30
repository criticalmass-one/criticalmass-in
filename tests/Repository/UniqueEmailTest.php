<?php declare(strict_types=1);

namespace Tests\Repository;

use App\Repository\UserRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261230010000;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** Jede Mailadresse gehoert hoechstens einem Konto (Issue #1703). */
final class UniqueEmailTest extends KernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->connection = static::getContainer()->get(Connection::class);
        // Index und Aenderungen verschwinden mit dem Rollback.
        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();

        parent::tearDown();
    }

    public function testIndexRejectsAnotherSpellingButAllowsAccountsWithoutAddress(): void
    {
        require_once dirname(__DIR__, 2) . '/migrations/Version20261230010000.php';
        // Andere Tests hinterlassen absichtlich doppelte Adressen aus der Zeit vor dem Index.
        $this->connection->executeStatement('UPDATE app_user u SET email = NULL WHERE EXISTS (SELECT 1 FROM app_user o WHERE LOWER(o.email) = LOWER(u.email) AND o.id < u.id)');
        $migration = new Version20261230010000($this->connection, new NullLogger());
        $migration->up(new Schema());

        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement());
        }

        $this->connection->executeStatement("UPDATE app_user SET email = NULL WHERE email IN ('cyclist@criticalmass.in', 'admin@criticalmass.in')");

        $this->expectException(UniqueConstraintViolationException::class);
        $this->connection->executeStatement("UPDATE app_user SET email = 'TestUser@criticalmass.in' WHERE id = (SELECT MIN(id) FROM app_user WHERE email IS NULL)");
    }

    public function testLockHoldsBackASecondRequestForTheSameAddress(): void
    {
        static::getContainer()->get(UserRepository::class)->lockEmail('Neu@example.org');

        $second = DriverManager::getConnection($this->connection->getParams());
        $try = static fn (string $email): bool => (bool) $second->fetchOne(
            'SELECT pg_try_advisory_xact_lock(hashtextextended(:email, 0))',
            ['email' => 'app_user.email:' . $email],
        );

        try {
            self::assertFalse($try('neu@example.org'));
            self::assertTrue($try('andere@example.org'));
        } finally {
            $second->close();
        }
    }
}
