<?php declare(strict_types=1);

namespace App\OAuth2;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Security\Webauthn\UserEntityRepository;
use Symfony\Component\Uid\Uuid;

/**
 * Kennung eines Kontos in OAuth2-Tokens: `user:<UUID>`.
 *
 * Ein Access-Token ist signiert, aber lesbar. Deshalb steht dort nicht
 * User::getUserIdentifier() (die Mailadresse), sondern der zufaellige Handle
 * des Kontos, der sich auch bei einem Mailwechsel nicht aendert.
 *
 * Bis 12/2026 trugen die Tokens die Mailadresse. Solche Access-Tokens gelten bis
 * zu ihrem Ablauf (eine Stunde) weiter, Refresh-Tokens stellt der
 * {@see SubjectAccessTokenRepository} beim naechsten Einloesen um.
 */
class TokenSubject
{
    private const string PREFIX = 'user:';

    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly UserEntityRepository $userEntityRepository,
    ) {
    }

    /**
     * Erzeugt und speichert den Handle, falls das Konto noch keinen hat.
     */
    public function of(User $user): string
    {
        return self::PREFIX . $this->userEntityRepository->resolveUserHandle($user);
    }

    /**
     * Alle Kennungen, unter denen Tokens dieses Kontos gespeichert sein koennen.
     *
     * @return list<string>
     */
    public static function allOf(User $user): array
    {
        $identifiers = [$user->getUserIdentifier()];

        if (null !== $user->getWebauthnUserHandle()) {
            $identifiers[] = self::PREFIX . $user->getWebauthnUserHandle();
        }

        return $identifiers;
    }

    public static function isSubject(string $identifier): bool
    {
        return str_starts_with($identifier, self::PREFIX) && !str_contains($identifier, '@');
    }

    public function find(string $identifier): ?User
    {
        if (!self::isSubject($identifier)) {
            return $this->userRepository->findOneByUserIdentifier($identifier);
        }

        $handle = substr($identifier, \strlen(self::PREFIX));

        return Uuid::isValid($handle) ? $this->userRepository->findOneBy(['webauthnUserHandle' => $handle]) : null;
    }
}
