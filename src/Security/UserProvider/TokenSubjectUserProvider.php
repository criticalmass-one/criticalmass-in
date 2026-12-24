<?php declare(strict_types=1);

namespace App\Security\UserProvider;

use App\Entity\User;
use App\OAuth2\TokenSubject;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * Laedt das Konto zu der Kennung aus einem OAuth2-Token ({@see TokenSubject}).
 * Nur fuer die Firewall `mcp`: Anderswo gilt diese Kennung nicht.
 *
 * @implements UserProviderInterface<User>
 */
final readonly class TokenSubjectUserProvider implements UserProviderInterface
{
    public function __construct(
        private TokenSubject $tokenSubject,
        private AccountUserProvider $accountUserProvider,
    ) {
    }

    public function loadUserByIdentifier(string $identifier): UserInterface
    {
        $user = $this->tokenSubject->find($identifier);

        if (null === $user) {
            $exception = new UserNotFoundException('No account for this token.');
            $exception->setUserIdentifier($identifier);

            throw $exception;
        }

        return $user;
    }

    public function refreshUser(UserInterface $user): UserInterface
    {
        return $this->accountUserProvider->refreshUser($user);
    }

    public function supportsClass(string $class): bool
    {
        return $this->accountUserProvider->supportsClass($class);
    }
}
