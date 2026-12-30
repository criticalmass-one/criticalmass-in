<?php declare(strict_types=1);

namespace App\Criticalmass\EmailChange;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use League\Bundle\OAuth2ServerBundle\Service\CredentialsRevokerInterface;
use Psr\Cache\CacheItemPoolInterface;

/**
 * Wechsel der Mailadresse. Die Adresse ist die Kennung der Anmeldung; sie gilt
 * deshalb erst, wenn der Link aus der Mail an die neue Adresse im selben Konto
 * bestaetigt wurde.
 *
 * Der Link traegt nur ein Zufallstoken, gespeichert wird dessen Hash.
 */
class EmailChanger
{
    public const int LIFETIME_SECONDS = 3600;

    public function __construct(
        private readonly CacheItemPoolInterface $cache,
        private readonly UserRepository $userRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly EmailChangeMailer $mailer,
        // Fehlt nur, wo die OAuth-Tokens nicht in der Datenbank liegen (Tests).
        private readonly ?CredentialsRevokerInterface $credentialsRevoker = null,
    ) {
    }

    public function request(User $user, string $newEmail): void
    {
        // Wer die Adresse schon benutzt, erfaehrt es nur in dieser Mail — die
        // Seite selbst verraet nicht, ob es zu einer Adresse ein Konto gibt.
        if ($this->userRepository->isEmailTaken($newEmail)) {
            $this->mailer->sendAlreadyInUse($newEmail);

            return;
        }

        $token = bin2hex(random_bytes(32));

        $item = $this->cache->getItem($this->key($token));
        $item->set([$user->getId(), $user->getEmail(), $newEmail]);
        $item->expiresAfter(self::LIFETIME_SECONDS);
        $this->cache->save($item);

        $this->mailer->sendConfirmation($newEmail, $token);
    }

    /**
     * Nur fuer das Konto, das den Wechsel angefordert hat, und nur solange sich
     * dessen Adresse seitdem nicht geaendert hat.
     */
    public function find(User $user, string $token): ?PendingEmailChange
    {
        $item = $this->cache->getItem($this->key($token));

        if (!$item->isHit()) {
            return null;
        }

        $pending = new PendingEmailChange(...$item->get());

        if ($pending->userId !== $user->getId() || $pending->currentEmail !== $user->getEmail()) {
            return null;
        }

        return $pending;
    }

    public function confirm(User $user, string $token): bool
    {
        $pending = $this->find($user, $token);

        if (null === $pending) {
            return false;
        }

        $this->cache->deleteItem($this->key($token));

        $changed = $this->entityManager->wrapInTransaction(function () use ($user, $pending): bool {
            $this->userRepository->lockEmail($pending->newEmail);

            if ($this->userRepository->isEmailTaken($pending->newEmail, $user)) {
                return false;
            }

            // Aeltere OAuth-Tokens haengen noch an der Adresse und gingen sonst an das
            // Konto ueber, das sie als naechstes benutzt. Die Kennung ist nie leer, das
            // Widerrufen trifft also nur Tokens dieses Kontos.
            $this->credentialsRevoker?->revokeCredentialsForUser($user);

            $user->setEmail($pending->newEmail);

            return true;
        });

        if (!$changed) {
            return false;
        }

        if ($pending->currentEmail) {
            $this->mailer->sendChanged($pending->currentEmail);
        }

        return true;
    }

    private function key(string $token): string
    {
        return 'email_change_'.hash('sha256', $token);
    }
}
