<?php declare(strict_types=1);

namespace Tests\Command\User;

use App\Entity\User;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class UserRoleCommandTest extends KernelTestCase
{
    private const string EMAIL = 'photodownloader@criticalmass.in';

    /**
     * @param array<string, mixed> $input
     */
    private function runUserRoleCommand(array $input, string $answer = 'yes'): CommandTester
    {
        $tester = new CommandTester((new Application(static::bootKernel()))->find('criticalmass:user:role'));
        $tester->setInputs([$answer]);
        $tester->execute($input);

        return $tester;
    }

    private function user(): User
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $em->clear();

        return $em->getRepository(User::class)->findOneBy(['email' => self::EMAIL]);
    }

    public function testGrantsAndRevokesARoleByEmail(): void
    {
        $this->runUserRoleCommand(['user' => self::EMAIL, '--revoke' => true]);

        $tester = $this->runUserRoleCommand(['user' => self::EMAIL]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertTrue($this->user()->hasRole('ROLE_ADMIN'));

        // Was schon da war, bleibt; ROLE_USER wird nie gespeichert.
        self::assertContains('ROLE_PHOTO_DOWNLOAD', $this->user()->getRoles());

        $this->runUserRoleCommand(['user' => self::EMAIL, '--revoke' => true]);

        self::assertFalse($this->user()->hasRole('ROLE_ADMIN'));
        self::assertContains('ROLE_PHOTO_DOWNLOAD', $this->user()->getRoles());
    }

    public function testFindsUsersById(): void
    {
        $this->runUserRoleCommand(['user' => self::EMAIL, '--revoke' => true]);

        $tester = $this->runUserRoleCommand(['user' => (string) $this->user()->getId(), 'role' => 'role_admin']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertTrue($this->user()->hasRole('ROLE_ADMIN'));

        $this->runUserRoleCommand(['user' => self::EMAIL, '--revoke' => true]);
    }

    public function testShowsTheAccountAndChangesNothingWithoutConfirmation(): void
    {
        $this->runUserRoleCommand(['user' => self::EMAIL, '--revoke' => true]);

        $tester = $this->runUserRoleCommand(['user' => self::EMAIL], 'no');

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('#'.$this->user()->getId(), $tester->getDisplay());
        self::assertFalse($this->user()->hasRole('ROLE_ADMIN'));
    }

    public function testRefusesAnAddressThatFitsSeveralAccounts(): void
    {
        static::bootKernel();
        $em = static::getContainer()->get('doctrine')->getManager();
        $address = sprintf('doppelt-%s@example.org', bin2hex(random_bytes(4)));
        $first = User::forEmail($address);
        $second = User::forEmail(ucfirst($address));
        $em->persist($first);
        $em->persist($second);
        $em->flush();
        $ids = [$first->getId(), $second->getId()];

        try {
            $tester = $this->runUserRoleCommand(['user' => $address]);

            self::assertSame(Command::FAILURE, $tester->getStatusCode());
            self::assertStringContainsString(sprintf('#%d, #%d', ...$ids), $tester->getDisplay());
        } finally {
            $em = static::getContainer()->get('doctrine')->getManager();

            foreach ($ids as $id) {
                $user = $em->find(User::class, $id);
                self::assertFalse($user->hasRole('ROLE_ADMIN'));
                $em->remove($user);
            }

            $em->flush();
        }
    }

    public function testRejectsUnknownUsersAndRoleUser(): void
    {
        self::assertSame(Command::FAILURE, $this->runUserRoleCommand(['user' => 'niemand@example.org'])->getStatusCode());
        self::assertSame(Command::INVALID, $this->runUserRoleCommand(['user' => self::EMAIL, 'role' => 'ROLE_USER'])->getStatusCode());
        self::assertSame(Command::INVALID, $this->runUserRoleCommand(['user' => self::EMAIL, 'role' => 'ADMIN'])->getStatusCode());
    }
}
