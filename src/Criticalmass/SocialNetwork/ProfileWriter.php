<?php declare(strict_types=1);

namespace App\Criticalmass\SocialNetwork;

use App\Criticalmass\SocialNetwork\FeedsApi\FeedsProfileRegistrar;
use App\Criticalmass\SocialNetwork\FeedsApi\FeedsProfileReleaser;
use App\Criticalmass\Visibility\ContentPlace;
use App\Entity\SocialNetworkProfile;
use App\Entity\User;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Anlegen, Aendern und Abschalten von Social-Media-Profilen, gemeinsam fuer
 * Webseite, API und MCP: Adresspruefung, Drosseln je Konto, Sperre je Profil und
 * der Abgleich mit feeds.
 *
 * Aendern und Abschalten darf jedes Konto (Wiki-Prinzip), ausser das persoenliche
 * Profil eines anderen Kontos (mayChange()). Die Drosseln daempfen
 * nur grosse Mengen; die Administration und die eigenen Dienste (kein Konto)
 * sind ausgenommen.
 */
class ProfileWriter
{
    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly FeedsProfileRegistrar $feedsProfileRegistrar,
        private readonly FeedsProfileReleaser $feedsProfileReleaser,
        private readonly LockFactory $lockFactory,
        #[Target('socialnetwork_add')]
        private readonly RateLimiterFactoryInterface $socialnetworkAddLimiter,
        #[Target('socialnetwork_change')]
        private readonly RateLimiterFactoryInterface $socialnetworkChangeLimiter,
    ) {
    }

    /**
     * Das Profil einer Stadt, Tour oder Mini-Mass pflegen alle, das eines Kontos nur
     * dieses selbst, die Administration und die eigenen Dienste.
     */
    public function mayChange(SocialNetworkProfile $profile, ?User $actor): bool
    {
        return null === $profile->getUser()
            || [] !== ContentPlace::placesOf($profile)
            || self::isPrivileged($actor)
            || $actor?->getId() === $profile->getUser()->getId();
    }

    /**
     * Speichert ein neues Profil und meldet es bei feeds an.
     *
     * @return bool false, wenn die Anmeldung fehlschlug; migrate-to-feeds holt sie nach
     *
     * @throws ProfileWriteException
     */
    public function create(SocialNetworkProfile $profile, ?User $actor): bool
    {
        $this->checkIdentifier($profile);
        $this->consume($this->socialnetworkAddLimiter, $actor, ProfileWriteRefusal::AddLimit);

        $manager = $this->registry->getManager();
        $manager->persist($profile);
        $manager->flush();

        if (!$this->feedsProfileRegistrar->register($profile)) {
            return false;
        }

        $manager->flush();

        return true;
    }

    /**
     * Aendert ein Profil. $apply traegt die Aenderungen ein und prueft sie; bei
     * false wird nichts gespeichert.
     *
     * Bei feeds haengt der Abruf an der Kennung. Wird sie oder das Netzwerk
     * geaendert, wird die neue Kennung sofort angemeldet und das alte feeds-Profil
     * geloest. Ein Speichern ohne solche Aenderung beruehrt feeds nicht, zaehlt
     * nicht gegen die Drossel und laesst aeltere Kennungen, wie sie sind.
     *
     * @param callable(): bool $apply
     *
     * @throws ProfileWriteException
     */
    public function update(SocialNetworkProfile $profile, ?User $actor, callable $apply): bool
    {
        $lock = $this->lock($profile);

        try {
            $manager = $this->registry->getManager();
            // Erst unter der Sperre den Stand lesen: Eine parallele Aenderung kann
            // die Feeds-ID inzwischen ersetzt haben.
            $manager->refresh($profile);
            $this->checkOwner($profile, $actor);
            $before = [$profile->getIdentifier(), $profile->getNetwork()];

            if (!$apply()) {
                return false;
            }

            if ([$profile->getIdentifier(), $profile->getNetwork()] !== $before) {
                try {
                    $this->checkIdentifier($profile);
                    $this->consume($this->socialnetworkChangeLimiter, $actor, ProfileWriteRefusal::ChangeLimit);
                } catch (ProfileWriteException $exception) {
                    $manager->refresh($profile);

                    throw $exception;
                }

                if ($profile->isEnabled()) {
                    $this->reregister($profile, $before);
                }
            }

            $manager->flush();

            return true;
        } finally {
            $lock->release();
        }
    }

    /**
     * Schaltet ein Profil ab und loest es bei feeds.
     *
     * @throws ProfileWriteException
     */
    public function disable(SocialNetworkProfile $profile, ?User $actor): void
    {
        $lock = $this->lock($profile);

        try {
            $manager = $this->registry->getManager();
            $manager->refresh($profile);

            $this->checkOwner($profile, $actor);

            if (!$profile->isEnabled()) {
                return;
            }

            $this->consume($this->socialnetworkChangeLimiter, $actor, ProfileWriteRefusal::ChangeLimit);
            $this->feedsProfileReleaser->disable($profile);
            $manager->flush();
        } finally {
            $lock->release();
        }
    }

    private function checkOwner(SocialNetworkProfile $profile, ?User $actor): void
    {
        if (!$this->mayChange($profile, $actor)) {
            throw new ProfileWriteException(ProfileWriteRefusal::Foreign);
        }
    }

    private static function isPrivileged(?User $actor): bool
    {
        return null === $actor || in_array('ROLE_ADMIN', $actor->getRoles(), true);
    }

    private function checkIdentifier(SocialNetworkProfile $profile): void
    {
        $network = $profile->getNetwork();
        $identifier = IdentifierPolicy::normalize((string) $profile->getIdentifier(), $network);

        if (!IdentifierPolicy::isAcceptable($identifier, $network)) {
            throw new ProfileWriteException(ProfileWriteRefusal::Identifier);
        }

        $profile->setIdentifier($identifier);
    }

    private function consume(RateLimiterFactoryInterface $limiter, ?User $actor, ProfileWriteRefusal $refusal): void
    {
        if (self::isPrivileged($actor)) {
            return;
        }

        if (!$limiter->create('user-' . $actor?->getId())->consume()->isAccepted()) {
            throw new ProfileWriteException($refusal);
        }
    }

    /**
     * Aenderungen an einem Profil laufen nacheinander, sonst meldeten zwei
     * gleichzeitige je eine Kennung an und eine davon bliebe bei feeds verwaist.
     */
    private function lock(SocialNetworkProfile $profile): SharedLockInterface
    {
        $lock = $this->lockFactory->createLock('socialnetwork_profile_' . $profile->getId(), 30.0);

        if (!$lock->acquire(false)) {
            throw new ProfileWriteException(ProfileWriteRefusal::Busy);
        }

        return $lock;
    }

    /**
     * @param array{?string, ?string} $before Kennung und Netzwerk vor der Aenderung
     */
    private function reregister(SocialNetworkProfile $profile, array $before): void
    {
        $oldFeedsProfileId = $profile->getFeedsProfileId();

        // Erst die neue Kennung anmelden, dann die alte loesen. Scheitert die
        // Anmeldung, bleibt die Feeds-ID leer und migrate-to-feeds holt sie nach;
        // die alte Adresse ist dann trotzdem die falsche und wird geloest.
        $profile->setFeedsProfileId(null);
        $this->feedsProfileRegistrar->register($profile);

        if (null === $oldFeedsProfileId || $oldFeedsProfileId === $profile->getFeedsProfileId()) {
            return;
        }

        if ($this->feedsProfileReleaser->release($oldFeedsProfileId, $profile)) {
            return;
        }

        // Die alte Adresse bleibt als abgeschaltetes Profil mit ihrer Feeds-ID
        // stehen, damit criticalmass:social-network:release-from-feeds das
        // Loesen nachholt.
        $this->registry->getManager()->persist((new SocialNetworkProfile())
            ->setUser($profile->getUser())
            ->setCity($profile->getCity())
            ->setRide($profile->getRide())
            ->setSubride($profile->getSubride())
            ->setIdentifier((string) $before[0])
            ->setNetwork((string) $before[1])
            ->setCreatedAt($profile->getCreatedAt())
            ->setCreatedBy($profile->getCreatedBy())
            ->setEnabled(false)
            ->setFeedsProfileId($oldFeedsProfileId));
    }
}
