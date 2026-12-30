<?php declare(strict_types=1);

namespace Tests\Criticalmass\EmailChange;

use App\Criticalmass\EmailChange\EmailChangeMailer;
use App\Criticalmass\EmailChange\EmailChanger;
use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use League\Bundle\OAuth2ServerBundle\Service\CredentialsRevokerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Security\Core\User\UserInterface;

final class EmailChangerTest extends TestCase
{
    public function testOAuthAccessOfTheOldAddressIsRevokedBeforeTheChange(): void
    {
        $user = (new User())->setEmail('alt@example.com');
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, 42);

        $token = null;
        $mailer = $this->createMock(EmailChangeMailer::class);
        $mailer->expects(self::once())->method('sendConfirmation')->willReturnCallback(
            static function (string $email, string $generated) use (&$token): void {
                $token = $generated;
            },
        );
        $mailer->expects(self::once())->method('sendChanged')->with('alt@example.com');

        $revoked = [];
        $revoker = $this->createMock(CredentialsRevokerInterface::class);
        $revoker->expects(self::once())->method('revokeCredentialsForUser')->willReturnCallback(
            static function (UserInterface $user) use (&$revoked): void {
                $revoked[] = $user->getUserIdentifier();
            },
        );

        $changer = new EmailChanger(
            new ArrayAdapter(),
            $this->createStub(UserRepository::class),
            $this->entityManager(),
            $mailer,
            $revoker,
        );

        $changer->request($user, 'neu@example.com');
        self::assertIsString($token);
        self::assertTrue($changer->confirm($user, $token));
        self::assertFalse($changer->confirm($user, $token));

        self::assertSame(['alt@example.com'], $revoked);
        self::assertSame('neu@example.com', $user->getEmail());
    }

    /**
     * Konten ohne Adresse tragen OAuth2-Tokens auf ihre Ersatzkennung. Auch die
     * werden widerrufen — und nur die: Eine leere Kennung haette alle Tokens ohne
     * Nutzer (Client-Credentials) getroffen.
     */
    public function testAccountWithoutAddressRevokesTokensOfItsOwnIdentifier(): void
    {
        $user = (new User())->setWebauthnUserHandle('11111111-2222-4333-8444-555555555555');
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, 43);

        $token = null;
        $mailer = $this->createMock(EmailChangeMailer::class);
        $mailer->method('sendConfirmation')->willReturnCallback(
            static function (string $email, string $generated) use (&$token): void {
                $token = $generated;
            },
        );
        $mailer->expects(self::never())->method('sendChanged');

        $revoked = [];
        $revoker = $this->createMock(CredentialsRevokerInterface::class);
        $revoker->expects(self::once())->method('revokeCredentialsForUser')->willReturnCallback(
            static function (UserInterface $user) use (&$revoked): void {
                $revoked[] = $user->getUserIdentifier();
            },
        );

        $changer = new EmailChanger(
            new ArrayAdapter(),
            $this->createStub(UserRepository::class),
            $this->entityManager(),
            $mailer,
            $revoker,
        );

        $changer->request($user, 'neu@example.com');
        self::assertTrue($changer->confirm($user, (string) $token));

        self::assertSame(['account:11111111-2222-4333-8444-555555555555'], $revoked);
        self::assertSame('neu@example.com', $user->getUserIdentifier());
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('wrapInTransaction')->willReturnCallback(static fn (callable $callback): mixed => $callback());

        return $entityManager;
    }
}
