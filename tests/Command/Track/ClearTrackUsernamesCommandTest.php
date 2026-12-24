<?php declare(strict_types=1);

namespace Tests\Command\Track;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** Jeder Test läuft in einer Transaktion, die am Ende zurückgerollt wird. */
class ClearTrackUsernamesCommandTest extends KernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = static::getContainer()->get(Connection::class);
        $this->connection->beginTransaction();
        $this->connection->executeStatement('UPDATE track SET username = NULL');
        $this->connection->executeStatement("UPDATE track SET username = 'frueherer-name' WHERE id IN (SELECT id FROM track ORDER BY id LIMIT 2)");
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();

        parent::tearDown();
    }

    public function testDryRunOnlyCounts(): void
    {
        self::assertStringContainsString('Would clear the username of 2 track(s)', $this->clearUsernames(['--dry-run' => true]));
        self::assertSame(2, $this->stored());
    }

    public function testClearsOnlyTheUsername(): void
    {
        $tracks = 'SELECT id, user_id, enabled, deleted, distance FROM track ORDER BY id';
        $before = $this->connection->fetchAllAssociative($tracks);

        self::assertStringContainsString('Cleared the username of 2 track(s)', $this->clearUsernames([]));
        self::assertSame(0, $this->stored());
        self::assertSame($before, $this->connection->fetchAllAssociative($tracks));
        self::assertStringContainsString('Cleared the username of 0 track(s)', $this->clearUsernames([]));
    }

    public function testTracksWithoutAnAccountAreKeptAndCounted(): void
    {
        $this->connection->executeStatement('UPDATE track SET user_id = NULL WHERE id = (SELECT MIN(id) FROM track WHERE username IS NOT NULL)');

        $dryRun = $this->clearUsernames(['--dry-run' => true]);
        self::assertStringContainsString('Skipping 1 track(s) without an account', $dryRun);
        self::assertStringContainsString('Would clear the username of 1 track(s)', $dryRun);

        self::assertStringContainsString('Cleared the username of 1 track(s)', $this->clearUsernames([]));
        self::assertSame(1, $this->stored());
    }

    private function stored(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM track WHERE username IS NOT NULL');
    }

    /** @param array<string, mixed> $input */
    private function clearUsernames(array $input): string
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('criticalmass:track:clear-usernames'));
        self::assertSame(0, $tester->execute($input));

        return $tester->getDisplay();
    }
}
