<?php declare(strict_types=1);

namespace Tests\Command\Api;

use App\Entity\ApiToken;
use App\Entity\User;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/** Transaktions-isoliert. */
final class PurgeAccessLogCommandTest extends KernelTestCase
{
    private Connection $connection;
    private CommandTester $tester;

    protected function setUp(): void
    {
        $this->tester = new CommandTester((new Application(self::bootKernel()))->find('criticalmass:api:purge-access-log'));
        $this->connection = static::getContainer()->get('doctrine')->getConnection();
        $this->connection->beginTransaction();
        $this->connection->executeStatement('DELETE FROM api_access_log');
        $userId = $this->connection->fetchOne('SELECT min(id) FROM app_user');
        self::assertNotFalse($userId);
        $token = (new ApiToken(static::getContainer()->get('doctrine')->getManager()->find(User::class, $userId)))->setName('Protokoll')->setPurpose('Test');
        $token->generate();
        $manager = static::getContainer()->get('doctrine')->getManager();
        $manager->persist($token);
        $manager->flush();

        foreach ([1, 29, 31, 400] as $days) {
            $this->connection->insert('api_access_log', [
                'api_token_id' => $token->getId(), 'created_at' => (new \DateTime(sprintf('-%d days', $days)))->format('Y-m-d H:i:s'),
                'method' => 'GET', 'path' => '/api/ride', 'status' => 200, 'duration_ms' => 1, 'ip' => '192.0.2.0',
            ]);
        }
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        parent::tearDown();
    }

    private function entries(): int
    {
        return (int) $this->connection->fetchOne('SELECT count(*) FROM api_access_log');
    }

    public function testDeletesOnlyOlderEntries(): void
    {
        self::assertSame(Command::SUCCESS, $this->tester->execute(['--days' => '30', '--dry-run' => true]));
        self::assertStringContainsString('Would delete 2 entries', $this->tester->getDisplay());
        self::assertSame(4, $this->entries());

        self::assertSame(Command::SUCCESS, $this->tester->execute(['--days' => '30']));
        self::assertSame(2, $this->entries());
    }

    public function testNeedsAPeriod(): void
    {
        foreach ([[], ['--days' => '0'], ['--days' => 'abc']] as $input) {
            self::assertSame(Command::INVALID, $this->tester->execute($input));
        }

        self::assertSame(4, $this->entries());
    }
}
