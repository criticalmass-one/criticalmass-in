<?php declare(strict_types=1);

namespace App\Security\UserProvider;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * Laedt Konten zu der Kennung aus User::getUserIdentifier() — fuer Sitzung,
 * Remember-me, Anmeldelink, Passkey und OAuth2-Tokens (Provider `users` in
 * security.yaml).
 *
 * Bis 12/2026 stand dort der Doctrine-Entity-Provider mit `property: email`.
 * Der fand Konten ohne Adresse nie wieder, und Symfony liess sie wegen der
 * leeren Kennung gar nicht erst hinein. Fuer Konten mit Adresse aendert sich
 * nichts: gesucht wird weiter genau nach der Adresse.
 *
 * @implements UserProviderInterface<User>
 */
final readonly class AccountUserProvider implements UserProviderInterface
{
    public function __construct(
        private UserRepository $userRepository,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function loadUserByIdentifier(string $identifier): UserInterface
    {
        $user = $this->userRepository->findOneByUserIdentifier($identifier);

        if (null === $user) {
            $exception = new UserNotFoundException(sprintf('User "%s" not found.', $identifier));
            $exception->setUserIdentifier($identifier);

            throw $exception;
        }

        return $user;
    }

    /**
     * Ueber den Primaerschluessel, wie der Doctrine-Provider: Adresse und
     * Kennung koennen sich seit dem letzten Aufruf geaendert haben.
     */
    public function refreshUser(UserInterface $user): UserInterface
    {
        if (!$user instanceof User) {
            throw new UnsupportedUserException(sprintf('Instances of "%s" are not supported.', get_debug_type($user)));
        }

        $refreshed = null !== $user->getId() ? $this->userRepository->find($user->getId()) : null;

        if (!$refreshed instanceof User) {
            $exception = new UserNotFoundException(sprintf('User with id %d not found.', (int) $user->getId()));
            $exception->setUserIdentifier((string) $user->getId());

            throw $exception;
        }

        $this->keepAccountIdentifier($user, $refreshed);

        return $refreshed;
    }

    /**
     * Ein Konto ohne Adresse, dessen Handle noch nicht in der Datenbank steht
     * (getUserIdentifier() erzeugt ihn bei Bedarf, gespeichert wurde er nie):
     * Ohne Abgleich bekaemen Sitzungs-Objekt und frisch geladenes Konto je einen
     * eigenen Handle, Symfony saehe zwei Kennungen und meldete ab.
     */
    private function keepAccountIdentifier(User $sessionUser, User $refreshed): void
    {
        if ($refreshed->hasMailLogin() || null !== $refreshed->getWebauthnUserHandle()) {
            return;
        }

        // Beide Objekte bekommen denselben Handle: Symfony vergleicht danach die
        // Kennung des Sitzungs-Objekts mit der des frisch geladenen.
        $handle = $sessionUser->ensureWebauthnUserHandle();
        $refreshed->setWebauthnUserHandle($handle);
        $this->entityManager->flush();
    }

    public function supportsClass(string $class): bool
    {
        return User::class === $class || is_subclass_of($class, User::class);
    }
}
