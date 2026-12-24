<?php declare(strict_types=1);

namespace App\Criticalmass\Profile;

use App\Entity\User;
use App\Repository\UserRepository;

/**
 * Das Konto, das jemand einem Konsolenbefehl nennt: Kontonummer, sonst
 * Mailadresse oder Benutzername. Passen mehrere Konten, wird keines gewaehlt.
 * Mit vorangestelltem # ist immer die Kontonummer gemeint.
 */
final readonly class AccountFinder
{
    /** Groesster Wert der Spalte id (integer). */
    private const int MAX_ID = 2147483647;

    public function __construct(private UserRepository $userRepository)
    {
    }

    /**
     * @throws AccountLookupException
     */
    public function byIdOrEmail(string $identifier): User
    {
        return $this->only($identifier, self::isId($identifier)
            ? $this->byId($identifier)
            : $this->userRepository->findAllByEmail($identifier));
    }

    /**
     * Ziffern ohne # koennen Kontonummer oder Benutzername sein.
     *
     * @throws AccountLookupException
     */
    public function byIdOrUsername(string $identifier): User
    {
        $users = self::isId($identifier) ? $this->byId($identifier) : [];

        if (!str_starts_with($identifier, '#')) {
            foreach ($this->userRepository->findBy(['username' => $identifier], ['id' => 'ASC']) as $user) {
                if (!\in_array($user, $users, true)) {
                    $users[] = $user;
                }
            }
        }

        return $this->only($identifier, $users);
    }

    private static function isId(string $identifier): bool
    {
        return 1 === preg_match('/^#?\d+$/D', $identifier);
    }

    /**
     * @return list<User>
     */
    private function byId(string $identifier): array
    {
        $id = (int) ltrim($identifier, '#');
        $user = $id <= self::MAX_ID ? $this->userRepository->find($id) : null;

        return null === $user ? [] : [$user];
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
            '"%s" passt auf mehrere Konten (%s). Bitte die Kontonummer mit vorangestelltem # angeben, in Anfuehrungszeichen.',
            $identifier,
            implode(', ', array_map(static fn (User $user): string => '#'.$user->getId(), $users)),
        ));
    }
}
