<?php declare(strict_types=1);

namespace Tests\Security\LoginLink;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Security\LoginLink\AccountCreatingLoginLinkHandler;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\Signature\SignatureHasher;
use Symfony\Component\Security\Http\LoginLink\Exception\InvalidLoginLinkException;
use Symfony\Component\Security\Http\LoginLink\LoginLinkDetails;
use Symfony\Component\Security\Http\LoginLink\LoginLinkHandlerInterface;

/**
 * Anmeldelinks gibt es nur fuer Adressen. Die Ersatzkennung eines Kontos ohne
 * Adresse (`account:<Handle>`) loest der Provider auf — ein Link darf trotzdem
 * nie darauf fuehren.
 */
final class AccountCreatingLoginLinkHandlerTest extends TestCase
{
    private const string HANDLE = '11111111-2222-4333-8444-555555555555';

    public function testNoLinkForAnAccountWithoutAddress(): void
    {
        $inner = $this->createMock(LoginLinkHandlerInterface::class);
        $inner->expects(self::never())->method('createLoginLink');

        $this->expectException(\LogicException::class);
        $this->handler($inner)->createLoginLink((new User())->setStravaId('4711')->setWebauthnUserHandle(self::HANDLE));
    }

    public function testLinkForAnAddress(): void
    {
        $details = new LoginLinkDetails('https://example.org/login_check', new \DateTimeImmutable('+10 minutes'));
        $inner = $this->createMock(LoginLinkHandlerInterface::class);
        $inner->expects(self::once())->method('createLoginLink')->willReturn($details);

        self::assertSame($details, $this->handler($inner)->createLoginLink(User::forEmail('jemand@example.org')));
    }

    public function testAccountIdentifierInTheLinkIsRejectedBeforeLookup(): void
    {
        $inner = $this->createMock(LoginLinkHandlerInterface::class);
        $inner->expects(self::never())->method('consumeLoginLink');

        $this->expectException(InvalidLoginLinkException::class);
        $this->handler($inner)->consumeLoginLink($this->request('account:'.self::HANDLE));
    }

    /**
     * Zweite Linie: Fuehrt ein Link doch auf ein Konto ohne Adresse, meldet er nicht an.
     */
    public function testLinkResolvingToAnAccountWithoutAddressIsRejected(): void
    {
        $inner = $this->createStub(LoginLinkHandlerInterface::class);
        $inner->method('consumeLoginLink')->willReturn((new User())->setWebauthnUserHandle(self::HANDLE));

        $this->expectException(InvalidLoginLinkException::class);
        $this->handler($inner)->consumeLoginLink($this->request('jemand@example.org'));
    }

    /**
     * Ein fehlendes Konto wird nur fuer die Adresse aus dem Link angelegt, nie fuer
     * eine andere Kennung.
     */
    public function testNoAccountIsCreatedForAnIdentifierThatIsNotTheLinkAddress(): void
    {
        $notFound = new UserNotFoundException();
        $notFound->setUserIdentifier('account:'.self::HANDLE);

        $inner = $this->createStub(LoginLinkHandlerInterface::class);
        $inner->method('consumeLoginLink')->willThrowException(new InvalidLoginLinkException('User not found.', 0, $notFound));

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('persist');

        $this->expectException(InvalidLoginLinkException::class);
        (new AccountCreatingLoginLinkHandler($inner, $entityManager, $this->createStub(UserRepository::class), $this->hasher()))->consumeLoginLink($this->request('jemand@example.org'));
    }

    public function testMissingAccountForTheLinkAddressIsCreated(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('wrapInTransaction')->willReturnCallback(static fn (callable $callback): mixed => $callback());
        $entityManager->expects(self::once())->method('persist');

        $user = (new AccountCreatingLoginLinkHandler($this->withoutAccount('neu@example.org'), $entityManager, $this->createStub(UserRepository::class), $this->hasher()))
            ->consumeLoginLink($this->signedRequest(User::forEmail('neu@example.org')));

        self::assertSame('neu@example.org', $user->getUserIdentifier());
        self::assertInstanceOf(User::class, $user);
        self::assertNotNull($user->getSecurityStamp());
    }

    /** Doppelklick: Der andere Aufruf hat das Konto angelegt, waehrend dieser auf die Sperre wartete. */
    public function testNoSecondAccountIsCreatedForTheSameAddress(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('wrapInTransaction')->willReturnCallback(static fn (callable $callback): mixed => $callback());
        $entityManager->expects(self::never())->method('persist');

        $repository = $this->createMock(UserRepository::class);
        $repository->expects(self::once())->method('lockEmail')->with('neu@example.org');
        $repository->method('isEmailTaken')->willReturn(true);

        $this->expectException(InvalidLoginLinkException::class);
        (new AccountCreatingLoginLinkHandler($this->withoutAccount('neu@example.org'), $entityManager, $repository, $this->hasher()))
            ->consumeLoginLink($this->signedRequest(User::forEmail('neu@example.org')));
    }

    /** Ein Link gehoert zu dem Konto, fuer das er ausgestellt wurde, und legt kein neues an. */
    public function testALinkOfAFormerAccountCreatesNoNewOne(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('persist');

        $this->expectException(InvalidLoginLinkException::class);
        (new AccountCreatingLoginLinkHandler($this->withoutAccount('neu@example.org'), $entityManager, $this->createStub(UserRepository::class), $this->hasher()))
            ->consumeLoginLink($this->signedRequest(User::forEmail('neu@example.org')->setId(4711)));
    }

    private function withoutAccount(string $email): LoginLinkHandlerInterface
    {
        $notFound = new UserNotFoundException();
        $notFound->setUserIdentifier($email);

        $inner = $this->createStub(LoginLinkHandlerInterface::class);
        $inner->method('consumeLoginLink')->willThrowException(new InvalidLoginLinkException('User not found.', 0, $notFound));

        return $inner;
    }

    private function hasher(): SignatureHasher
    {
        return new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['loginLinkFingerprint'], 'test');
    }

    private function signedRequest(User $user): Request
    {
        $expires = time() + 600;

        return Request::create('/login_check', 'POST', ['user' => $user->getUserIdentifier(), 'expires' => (string) $expires, 'hash' => $this->hasher()->computeSignatureHash($user, $expires)]);
    }

    private function handler(LoginLinkHandlerInterface $inner): AccountCreatingLoginLinkHandler
    {
        return new AccountCreatingLoginLinkHandler($inner, $this->createStub(EntityManagerInterface::class), $this->createStub(UserRepository::class), $this->hasher());
    }

    private function request(string $user): Request
    {
        return Request::create('/login_check', 'POST', ['user' => $user, 'expires' => (string) (time() + 600), 'hash' => 'x']);
    }
}
