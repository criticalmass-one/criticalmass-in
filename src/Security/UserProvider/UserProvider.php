<?php declare(strict_types=1);

namespace App\Security\UserProvider;

use App\Criticalmass\Mail\EmailNormalizer;
use App\Criticalmass\Profile\Username\UsernameGuard;
use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectRepository;
use HWI\Bundle\OAuthBundle\OAuth\Response\UserResponseInterface;
use HWI\Bundle\OAuthBundle\Security\Core\Exception\AccountNotLinkedException;
use HWI\Bundle\OAuthBundle\Security\Core\User\OAuthAwareUserProviderInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

class UserProvider implements UserProviderInterface, OAuthAwareUserProviderInterface
{
    private EntityManagerInterface $em;
    /** @var class-string<User> */
    private string $class = User::class;
    private ?ObjectRepository $repository = null;

    /**
     * @var array<string, string>
     */
    private array $properties = [
        'identifier' => 'id',
    ];

    /**
     * Anbieter, deren Mailadresse ein neues Konto uebernimmt (Fund F37,
     * Entscheidung des Nutzers vom 21.12.2026).
     *
     * ANNAHME, nicht belegt: Meta dokumentiert fuer das Feld `email` nur, dass es
     * fehlt, wenn keine gueltige Adresse vorliegt. Dass eine gelieferte Adresse
     * bestaetigt ist, ist gaengige Praxis, aber nicht ausdruecklich zugesagt.
     * Liefert Facebook je eine unbestaetigte Adresse, ist die Vorab-Uebernahme
     * (jemand legt ein Konto mit fremder Adresse an, bevor deren Inhaberin sich
     * registriert) wieder moeglich. Gemildert dadurch, dass nur freie Adressen
     * uebernommen werden: ein bestehendes Konto ist nie betroffen.
     *
     * Strava liefert keine Adresse; kaeme dort je eine, waere ihr Status unbekannt.
     */
    private const array EMAIL_TRUSTED_RESOURCE_OWNERS = ['facebook'];

    /**
     * @param string                $class      User entity class to load
     * @param array<string, string> $properties Mapping of resource owners to properties
     */
    public function __construct(
        ManagerRegistry $registry,
        array $properties,
        private readonly UsernameGuard $usernameGuard,
        private readonly LoggerInterface $logger,
        ?string $managerName = null,
    ) {
        $em = $registry->getManager($managerName);

        if (!$em instanceof EntityManagerInterface) {
            throw new \LogicException(sprintf('Expected %s, got %s.', EntityManagerInterface::class, get_debug_type($em)));
        }

        $this->em = $em;
        $this->properties = array_merge($this->properties, $properties);
    }

    /**
     * Erst genau suchen, dann schreibungsblind.
     *
     * MySQL vergleicht Text ueber die Kollation ohnehin schreibungsblind,
     * PostgreSQL nicht. Ohne den zweiten Versuch kaeme sich nach dem
     * Plattformwechsel niemand mehr anmelden, der seinen Namen anders schreibt
     * als er gespeichert ist — auf der Produktion tragen 3981 von 21140
     * Benutzernamen Grossbuchstaben.
     *
     * Der genaue Treffer behaelt Vorrang. Gaebe es je zwei Konten, die sich nur
     * in der Schreibung unterscheiden — heute gibt es keins —, bliebe die
     * Anmeldung damit eindeutig statt zufaellig.
     */
    public function loadUserByIdentifier(string $identifier): UserInterface
    {
        $user = $this->findUser(['username' => $identifier])
            ?? $this->findUserIgnoringCase($identifier);

        if (!$user) {
            throw $this->createUserNotFoundException($identifier, sprintf("User '%s' not found.", $identifier));
        }

        return $user;
    }

    private function findUserIgnoringCase(string $identifier): ?UserInterface
    {
        $repository = $this->repository();

        if (!$repository instanceof EntityRepository) {
            return null;
        }

        $treffer = $repository->createQueryBuilder('u')
            ->where('LOWER(u.username) = :username')
            ->setParameter('username', mb_strtolower($identifier))
            // Zwei holen, um Mehrdeutigkeit zu erkennen, statt sie zu uebersehen.
            ->setMaxResults(2)
            ->getQuery()
            ->getResult();

        // Bei mehr als einem Treffer ist nicht entschieden, wer gemeint ist.
        // Dann niemanden einlassen, statt den Falschen.
        return 1 === count($treffer) ? $treffer[0] : null;
    }

    /**
     * Symfony <5.4 BC layer.
     *
     * @param string $username
     *
     * @return UserInterface
     */
    public function loadUserByUsername($username)
    {
        return $this->loadUserByIdentifier($username);
    }

    public function loadUserByOAuthUserResponse(UserResponseInterface $response): ?UserInterface
    {
        $resourceOwnerName = $response->getResourceOwner()->getName();

        if (!isset($this->properties[$resourceOwnerName])) {
            throw new \RuntimeException(sprintf("No property defined for entity for resource owner '%s'.", $resourceOwnerName));
        }

        try {
            $username = (string) (method_exists($response, 'getUserIdentifier') ? $response->getUserIdentifier() : $response->getUsername());
        } catch (\InvalidArgumentException) {
            // Der Anbieter hat statt eines Profils eine Fehlermeldung geschickt. Das ist eine
            // gescheiterte Anmeldung, kein Serverfehler.
            $username = '';
        }

        // Ohne Kennung des Anbieters landeten alle solchen Anmeldungen im selben Konto.
        if ('' === trim($username)) {
            $data = $response->getData();
            $this->logger->error('OAuth login without user identifier', [
                'resource_owner' => $resourceOwnerName,
                'message' => $data['message'] ?? null,
                'errors' => $data['errors'] ?? $data['error'] ?? null,
            ]);

            throw $this->createUserNotFoundException($username, sprintf("No user identifier from resource owner '%s'.", $resourceOwnerName));
        }

        if (null === $user = $this->findUser([$this->properties[$resourceOwnerName] => $username])) {
            $user = $this->createUser($response, $resourceOwnerName, $username);
        }

        $this->storeAccountIdentifier($user);

        return $user;
    }

    /**
     * Konten ohne Adresse melden sich mit `account:<Handle>` an
     * (User::getUserIdentifier()). Der Handle muss vor der Anmeldung in der
     * Datenbank stehen, sonst bekaeme das Konto bei jedem Aufruf eine neue
     * Kennung, und Sitzung wie Remember-me-Cookie passten nicht mehr.
     */
    private function storeAccountIdentifier(UserInterface $user): void
    {
        if (!$user instanceof User || $user->hasMailLogin() || null !== $user->getWebauthnUserHandle()) {
            return;
        }

        $user->ensureWebauthnUserHandle();
        $this->em->flush();
    }

    public function refreshUser(UserInterface $user): UserInterface
    {
        $accessor = PropertyAccess::createPropertyAccessor();
        $identifier = $this->properties['identifier'];
        if (!$accessor->isReadable($user, $identifier) || !$this->supportsClass($user::class)) {
            throw new UnsupportedUserException(sprintf('Instances of "%s" are not supported.', $user::class));
        }

        $userId = $accessor->getValue($user, $identifier);

        $username = $user->getUserIdentifier();

        if (null === $user = $this->findUser([$identifier => $userId])) {
            throw $this->createUserNotFoundException($username, sprintf('User with ID "%d" could not be reloaded.', $userId));
        }

        return $user;
    }

    public function supportsClass($class): bool
    {
        return $class === $this->class || is_subclass_of($class, $this->class);
    }

    private function findUser(array $criteria): ?UserInterface
    {
        return $this->repository()->findOneBy($criteria);
    }

    /**
     * @return ObjectRepository<User>
     */
    private function repository(): ObjectRepository
    {
        if (null === $this->repository) {
            $this->repository = $this->em->getRepository($this->class);
        }

        return $this->repository;
    }

    /**
     * Neues Konto fuer eine Facebook- oder Strava-Kennung, die noch keinem Konto
     * gehoert.
     *
     * Die Adresse ist die Kennung des Anmeldelinks: Wer per Link mit ihr kommt,
     * landet in diesem Konto. Uebernommen wird sie deshalb nur von Facebook (nach
     * gaengiger Praxis bestaetigt, nicht zugesagt, siehe
     * EMAIL_TRUSTED_RESOURCE_OWNERS), nur wenn sie gueltig ist und nur, wenn
     * kein anderes Konto sie in irgendeiner Schreibweise traegt. Sonst entsteht
     * das Konto ohne Adresse und meldet sich mit `account:<Handle>` an; eine
     * Adresse kommt dann ueber den Mailwechsel mit Bestaetigungslink dazu.
     */
    private function createUser(UserResponseInterface $response, string $resourceOwnerName, string $identifier): User
    {
        $user = new User();

        $accessor = PropertyAccess::createPropertyAccessor();
        $accessor->setValue($user, $this->properties[$resourceOwnerName], $identifier);

        $user->setEnabled(true);
        // Wie beim Login-Link: alte Remember-me-Cookies zur selben Adresse passen nicht.
        $user->renewSecurityStamp();

        $email = $this->adoptableEmail($response, $resourceOwnerName);

        $nickname = trim((string) $response->getNickname());

        $this->em->wrapInTransaction(function () use ($user, $email, $nickname): void {
            $this->userRepository()->lockUsernames();

            // Der Name des Anbieters darf kein bestehendes Konto, keine Funktion und
            // nicht die Plattform nachahmen (F36); sonst der voreingestellte Name,
            // aendern geht im Profil.
            $user->setUsername('' !== $nickname && $this->isUsableNickname($nickname) ? $nickname : User::DEFAULT_USERNAME);

            if (null !== $email) {
                $this->userRepository()->lockEmail($email);
            }

            if (null !== $email && !$this->userRepository()->isEmailTaken($email)) {
                $user->setEmail($email);
            } else {
                // Kennung `account:<Handle>` steht vor der Anmeldung in der Datenbank.
                $user->ensureWebauthnUserHandle();
            }

            $this->em->persist($user);
        });

        return $user;
    }

    private function adoptableEmail(UserResponseInterface $response, string $resourceOwnerName): ?string
    {
        if (!\in_array($resourceOwnerName, self::EMAIL_TRUSTED_RESOURCE_OWNERS, true)) {
            return null;
        }

        $email = EmailNormalizer::normalize((string) $response->getEmail());

        if ('' === $email || !str_contains($email, '@')) {
            return null;
        }

        try {
            new Address($email);
        } catch (\Throwable) {
            return null;
        }

        return $this->userRepository()->isEmailTaken($email) ? null : $email;
    }

    private function isUsableNickname(string $nickname): bool
    {
        // Dieselben Grenzen wie UsernameType.
        if (mb_strlen($nickname) > UsernameGuard::MAX_LENGTH || 1 === preg_match('/https?\:\/\//', $nickname)) {
            return false;
        }

        return !$this->usernameGuard->isReserved($nickname)
            && !$this->usernameGuard->isConfusable($nickname)
            && !$this->usernameGuard->isTaken($nickname);
    }

    private function userRepository(): UserRepository
    {
        $repository = $this->repository();

        if (!$repository instanceof UserRepository) {
            throw new \LogicException(sprintf('Expected %s, got %s.', UserRepository::class, get_debug_type($repository)));
        }

        return $repository;
    }

    private function createUserNotFoundException(string $username, string $message): UserNotFoundException
    {
        $exception = new AccountNotLinkedException($message);
        $exception->setUserIdentifier($username);

        return $exception;
    }
}
