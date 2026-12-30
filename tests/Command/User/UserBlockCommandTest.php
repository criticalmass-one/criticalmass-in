<?php declare(strict_types=1);

namespace Tests\Command\User;

use App\Entity\User;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class UserBlockCommandTest extends KernelTestCase
{
    private const string EMAIL = 'cyclist@criticalmass.in';

    protected function tearDown(): void
    {
        $this->user()->setBlockedAt(null);
        static::getContainer()->get('doctrine')->getManager()->flush();

        parent::tearDown();
    }

    public function testBlocksAndUnblocksWithoutTouchingEnabled(): void
    {
        $enabled = $this->user()->isEnabled();

        self::assertSame(Command::SUCCESS, $this->runBlockCommand(['user' => self::EMAIL])->getStatusCode());
        self::assertTrue($this->user()->isBlocked());
        self::assertSame($enabled, $this->user()->isEnabled());

        self::assertSame(Command::SUCCESS, $this->runBlockCommand(['user' => (string) $this->user()->getId(), '--unblock' => true])->getStatusCode());
        self::assertFalse($this->user()->isBlocked());
    }

    public function testBlockingAgainKeepsTheFirstDate(): void
    {
        $since = new \DateTimeImmutable('2026-01-02 03:04:05');
        $this->user()->setBlockedAt($since);
        static::getContainer()->get('doctrine')->getManager()->flush();

        $this->runBlockCommand(['user' => self::EMAIL]);

        self::assertEquals($since, $this->user()->getBlockedAt());
    }

    public function testBlockedAdministratorsAreNoLongerNotified(): void
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $em->getConnection()->beginTransaction();

        try {
            $user = $this->user()->setRoles(['ROLE_ADMIN']);
            $em->flush();
            $admins = static fn (): array => array_map(static fn (User $admin): ?int => $admin->getId(), $em->getRepository(User::class)->findAdmins());
            self::assertContains($user->getId(), $admins());

            $user->setBlockedAt(new \DateTimeImmutable());
            $em->flush();
            self::assertNotContains($user->getId(), $admins());
        } finally {
            $em->getConnection()->rollBack();
        }
    }

    public function testRejectsUnknownAccounts(): void
    {
        self::assertSame(Command::FAILURE, $this->runBlockCommand(['user' => 'niemand@example.org'])->getStatusCode());
        self::assertSame(Command::FAILURE, $this->runBlockCommand(['user' => '999999999'])->getStatusCode());
    }

    /**
     * @param array<string, mixed> $input
     */
    private function runBlockCommand(array $input): CommandTester
    {
        $tester = new CommandTester((new Application(static::bootKernel()))->find('criticalmass:user:block'));
        $tester->execute($input);

        return $tester;
    }

    private function user(): User
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $em->clear();

        return $em->getRepository(User::class)->findOneBy(['email' => self::EMAIL]);
    }
}
