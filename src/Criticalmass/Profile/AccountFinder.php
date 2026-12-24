<?php declare(strict_types=1);

namespace App\Criticalmass\Profile;

use App\Entity\User;
use App\Repository\UserRepository;

/**
 * Das Konto, das jemand einem Konsolenbefehl nennt: Kontonummer, sonst
 * Mailadresse oder Benutzername. Passen mehrere Konten, wird keines gewaehlt.
 */
final readonly class AccountFinder
{
    public function __construct(private UserRepository $userRepository)
    {
    }

    /**
     * @throws AccountLookupException
     */
    public function byIdOrEmail(string $identifier): User
    {
        return $this->byId($identifier)
            ?? $this->only($identifier, $this->userRepository->findAllByEmail($identifier));
    }

    /**
     * Besteht ein Benutzername nur aus Ziffern, gilt er als Kontonummer.
     *
     * @throws AccountLookupException
     */
    public function byIdOrUsername(string $identifier): User
    {
        return $this->byId($identifier)
            ?? $this->only($identifier, $this->userRepository->findBy(['username' => $identifier], ['id' => 'ASC']));
    }

    private function byId(string $identifier): ?User
    {
        if (!ctype_digit($identifier)) {
            return null;
        }

        return $this->userRepository->find((int) $identifier) ?? $this->only($identifier, []);
    }

    /**
     * @param array<User> $users
     */
    private function only(string $identifier, array $users): User
    {
        if (1 === \count($users)) {
            return array_values($users)[0];
        }

        if ([] === $users) {
            throw new AccountLookupException(sprintf('Kein Konto zu "%s" gefunden.', $identifier));
        }

        throw new AccountLookupException(sprintf(
            '"%s" passt auf mehrere Konten (%s). Bitte die Kontonummer angeben.',
            $identifier,
            implode(', ', array_map(static fn (User $user): string => '#'.$user->getId(), $users)),
        ));
    }
}
