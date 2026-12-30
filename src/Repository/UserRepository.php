<?php declare(strict_types=1);

namespace App\Repository;

use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;
use Symfony\Component\Uid\Uuid;

class UserRepository extends ServiceEntityRepository implements PasswordUpgraderInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    public function save(User $entity, bool $flush = false): void
    {
        $this->getEntityManager()->persist($entity);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remove(User $entity, bool $flush = false): void
    {
        $this->getEntityManager()->remove($entity);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Das Konto zur Adresse aus dem Login-Formular.
     *
     * Neue Konten legen wir klein geschrieben an, aeltere stehen teils mit
     * Grossbuchstaben in der Datenbank. Wer seine Adresse genau so eintippt, wie
     * sie gespeichert ist, landet in diesem Konto; sonst entscheidet der Vergleich
     * ohne Gross- und Kleinschreibung, bei mehreren Treffern das aelteste Konto.
     *
     * Deshalb die Eingabe nur getrimmt uebergeben, nicht klein geschrieben: Sonst
     * traefe der exakte Vergleich nur noch klein gespeicherte Adressen.
     */
    public function findOneByLoginEmail(string $email): ?User
    {
        $email = trim($email);

        if ('' === $email) {
            return null;
        }

        $exact = $this->findOneBy(['email' => $email]);

        if (null !== $exact) {
            return $exact;
        }

        return $this->createQueryBuilder('u')
            ->where('LOWER(u.email) = :email')
            ->setParameter('email', mb_strtolower($email))
            ->orderBy('u.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Gegenstueck zu User::getUserIdentifier(): findet das Konto zu einer Kennung
     * aus Sitzung, Remember-me-Cookie, Passkey oder OAuth2-Token.
     *
     * Eine Ersatzkennung (`account:<Handle>`) gilt nur, solange das Konto keine
     * Adresse hat — danach ist die Adresse seine Kennung, und alte Cookies oder
     * Tokens auf die Ersatzkennung enden. So bezeichnet jede Kennung hoechstens
     * ein Konto, und jedes Konto hat genau eine.
     */
    public function findOneByUserIdentifier(string $identifier): ?User
    {
        if ('' === trim($identifier)) {
            return null;
        }

        if (User::isAccountIdentifier($identifier)) {
            $handle = substr($identifier, \strlen(User::ACCOUNT_IDENTIFIER_PREFIX));

            if (!Uuid::isValid($handle)) {
                return null;
            }

            $user = $this->findOneBy(['webauthnUserHandle' => $handle]);

            return $user instanceof User && !$user->hasMailLogin() ? $user : null;
        }

        // Adressen ohne '@' sind keine Kennung (User::hasMailLogin()).
        if (!str_contains($identifier, '@')) {
            return null;
        }

        $user = $this->findOneBy(['email' => $identifier]);

        return $user instanceof User && $user->hasMailLogin() ? $user : null;
    }

    /**
     * Laesst gleichzeitige Anfragen, die dieselbe Adresse vergeben wollen,
     * nacheinander laufen: vor isEmailTaken() innerhalb der Transaktion aufrufen,
     * die danach schreibt. Die Sperre endet mit der Transaktion. Dahinter steht der
     * eindeutige Index app_user_email_lower_unique.
     */
    public function lockEmail(string $email): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'SELECT pg_advisory_xact_lock(hashtextextended(:email, 0))',
            ['email' => 'app_user.email:' . mb_strtolower(trim($email))],
        );
    }

    /**
     * Laesst alle, die gerade einen Benutzernamen vergeben, nacheinander laufen: vor
     * UsernameGuard::isTaken() innerhalb der Transaktion aufrufen, die danach schreibt.
     * Eine Sperre fuer alle Namen, weil auch aehnliche als vergeben gelten.
     */
    public function lockUsernames(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))',
            ['key' => 'app_user.username'],
        );
    }

    public function isEmailTaken(string $email, ?User $except = null): bool
    {
        $builder = $this->createQueryBuilder('u')
            ->select('COUNT(u.id)')
            ->where('LOWER(u.email) = :email')
            ->setParameter('email', mb_strtolower($email));

        if (null !== $except) {
            $builder->andWhere('u.id != :except')->setParameter('except', $except->getId());
        }

        return 0 < (int) $builder->getQuery()->getSingleScalarResult();
    }

    /**
     * Alle Konten mit dieser Adresse in irgendeiner Schreibweise.
     *
     * @return list<User>
     */
    public function findAllByEmail(string $email): array
    {
        return $this->createQueryBuilder('u')
            ->where('LOWER(u.email) = :email')
            ->setParameter('email', mb_strtolower(trim($email)))
            ->orderBy('u.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Alle nicht gesperrten Konten mit der Rolle ROLE_ADMIN; sie bekommen die Mails an
     * die Admins.
     *
     * Die Rollen liegen als JSON in einer Spalte, die DQL nicht durchsuchen kann;
     * deshalb rohes SQL. `roles::text` ist PostgreSQL.
     *
     * @return list<User>
     */
    public function findAdmins(): array
    {
        $ids = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            "SELECT id FROM app_user WHERE roles::text LIKE '%\"ROLE_ADMIN\"%' AND blocked_at IS NULL"
        );

        if ([] === $ids) {
            return [];
        }

        return $this->findBy(['id' => $ids]);
    }

    /**
     * Used to upgrade (rehash) the user's password automatically over time.
     */
    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if (!$user instanceof User) {
            throw new UnsupportedUserException(sprintf('Instances of "%s" are not supported.', \get_class($user)));
        }

        $user->setPassword($newHashedPassword);

        $this->save($user, true);
    }

//    /**
//     * @return User[] Returns an array of User objects
//     */
//    public function findByExampleField($value): array
//    {
//        return $this->createQueryBuilder('u')
//            ->andWhere('u.exampleField = :val')
//            ->setParameter('val', $value)
//            ->orderBy('u.id', 'ASC')
//            ->setMaxResults(10)
//            ->getQuery()
//            ->getResult()
//        ;
//    }

//    public function findOneBySomeField($value): ?User
//    {
//        return $this->createQueryBuilder('u')
//            ->andWhere('u.exampleField = :val')
//            ->setParameter('val', $value)
//            ->getQuery()
//            ->getOneOrNullResult()
//        ;
//    }

    /**
     * Loest Profiladressen (/forum/user/{username}, Statusbeitraege) eindeutig auf
     * (F36). Bis 12/2026 waren Benutzernamen nicht eindeutig; ohne Sortierung
     * entschied die Datenbank, welches Konto unter einem Namen erschien. Das
     * aelteste Konto behaelt die Adresse.
     */
    public function findOneByUsernameOldestFirst(string $username): ?User
    {
        return $this->createQueryBuilder('u')
            ->where('u.username = :username')
            ->setParameter('username', $username)
            ->orderBy('u.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
