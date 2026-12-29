<?php declare(strict_types=1);

namespace App\Security\Webauthn;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Webauthn\Bundle\Repository\CanRegisterUserEntity;
use Webauthn\Bundle\Repository\PublicKeyCredentialUserEntityRepositoryInterface;
use Webauthn\PublicKeyCredentialUserEntity;

/**
 * Übersetzt zwischen der App\Entity\User und dem, was WebAuthn einen Nutzer nennt.
 *
 * Zwei Kennungen sind dabei im Spiel und dürfen nicht verwechselt werden: der `name`
 * ist User::getUserIdentifier() — die E-Mail-Adresse, bei Konten ohne Adresse
 * (Facebook/Strava) `account:<Handle>` —, weil der Security-Provider darüber auflöst
 * und der Passwortmanager ihn dem Nutzer anzeigt. Die `id` ist der User-Handle — eine
 * eigene UUID, die eine Adressänderung überlebt. Bei der Anmeldung sucht das Bundle
 * das Konto über den Handle und berechnet den `name` neu; bekommt ein Konto ohne
 * Adresse später eine, bleiben seine Passkeys also gültig.
 */
readonly class UserEntityRepository implements PublicKeyCredentialUserEntityRepositoryInterface, CanRegisterUserEntity
{
    public function __construct(
        private UserRepository $userRepository,
        private ManagerRegistry $managerRegistry,
    ) {
    }

    public function findOneByUsername(string $username): ?PublicKeyCredentialUserEntity
    {
        $user = $this->userRepository->findOneByUserIdentifier($username);

        return $user instanceof User ? $this->createUserEntity($user) : null;
    }

    public function findOneByUserHandle(string $userHandle): ?PublicKeyCredentialUserEntity
    {
        $user = $this->userRepository->findOneBy(['webauthnUserHandle' => $userHandle]);

        return $user instanceof User ? $this->createUserEntity($user) : null;
    }

    /**
     * Passkeys lassen sich nur im eingeloggten Zustand anlegen, der Nutzer existiert an
     * dieser Stelle also längst. Es gibt nichts zu speichern.
     */
    public function saveUserEntity(PublicKeyCredentialUserEntity $userEntity): void
    {
    }

    public function createUserEntity(User $user): PublicKeyCredentialUserEntity
    {
        // Erst den Handle sichern: Bei Konten ohne Adresse steckt er im Namen.
        $userHandle = $this->resolveUserHandle($user);

        return PublicKeyCredentialUserEntity::create(
            $user->getUserIdentifier(),
            $userHandle,
            (string) $user->getUsername(),
        );
    }

    /**
     * Bestandskonten haben noch keinen Handle. Er wird beim ersten Kontakt mit WebAuthn
     * erzeugt, damit die Migration ohne Backfill über alle Nutzer auskommt.
     */
    public function resolveUserHandle(User $user): string
    {
        $generated = null === $user->getWebauthnUserHandle();
        $userHandle = $user->ensureWebauthnUserHandle();
        $entityManager = $this->managerRegistry->getManager();

        if ($generated || $this->isUnsaved($entityManager, $user, $userHandle)) {
            $entityManager->flush();
        }

        return $userHandle;
    }

    /**
     * Den Handle kann auch User::getUserIdentifier() eben erst erzeugt haben (Konto
     * ohne Adresse), ohne ihn zu speichern. Dann zaehlt der Stand der Datenbank.
     */
    private function isUnsaved(ObjectManager $entityManager, User $user, string $userHandle): bool
    {
        if (!$entityManager instanceof EntityManagerInterface || !$entityManager->contains($user)) {
            return false;
        }

        return ($entityManager->getUnitOfWork()->getOriginalEntityData($user)['webauthnUserHandle'] ?? null) !== $userHandle;
    }
}
