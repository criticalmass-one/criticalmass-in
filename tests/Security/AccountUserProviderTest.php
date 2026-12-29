<?php declare(strict_types=1);

namespace Tests\Security;

use App\Entity\User;
use App\Security\UserProvider\AccountUserProvider;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Uid\Uuid;

/**
 * Der Provider der Firewalls (Sitzung, Remember-me, Anmeldelink, Passkey,
 * OAuth2) muss jedes Konto ueber genau die Kennung finden, die
 * User::getUserIdentifier() liefert — auch Konten ohne Adresse.
 */
final class AccountUserProviderTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private AccountUserProvider $provider;

    /** @var list<User> */
    private array $created = [];

    protected function setUp(): void
    {
        self::bootKernel();

        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->provider = self::getContainer()->get(AccountUserProvider::class);
    }

    protected function tearDown(): void
    {
        foreach ($this->created as $user) {
            $managed = $this->entityManager->find(User::class, $user->getId());

            if (null !== $managed) {
                $this->entityManager->remove($managed);
            }
        }

        $this->entityManager->flush();

        parent::tearDown();
    }

    public function testFirewallsUseThisProvider(): void
    {
        self::assertInstanceOf(AccountUserProvider::class, self::getContainer()->get('security.user.provider.concrete.users'));
    }

    public function testAccountWithAddressIsFoundByItsAddress(): void
    {
        $user = $this->create(sprintf('provider-%s@example.org', bin2hex(random_bytes(4))));

        self::assertSame($user->getId(), $this->load($user->getUserIdentifier())->getId());
    }

    public function testAccountWithoutAddressIsFoundByItsAccountIdentifier(): void
    {
        $user = $this->create(null);
        $identifier = $user->getUserIdentifier();

        $this->entityManager->clear();

        self::assertSame($user->getId(), $this->load($identifier)->getId());
        self::assertSame($identifier, $this->load($identifier)->getUserIdentifier(), 'Kennung bleibt nach dem Neuladen gleich');
    }

    /**
     * Sobald das Konto eine Adresse hat, ist die Adresse seine Kennung. Alte
     * Cookies und OAuth2-Tokens auf die Ersatzkennung gelten dann nicht mehr.
     */
    public function testAccountIdentifierStopsWorkingOnceTheAccountHasAnAddress(): void
    {
        $user = $this->create(null);
        $identifier = $user->getUserIdentifier();
        $user->setEmail(sprintf('provider-%s@example.org', bin2hex(random_bytes(4))));
        $this->entityManager->flush();
        $this->entityManager->clear();

        $this->expectException(UserNotFoundException::class);
        $this->provider->loadUserByIdentifier($identifier);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function identifiersThatNameNobody(): iterable
    {
        yield 'leer' => [''];
        yield 'nur Leerzeichen' => ['   '];
        yield 'Vorsatz ohne Handle' => ['account:'];
        yield 'kein UUID' => ['account:1'];
        yield 'unbekannter Handle' => ['account:'.Uuid::v4()->toRfc4122()];
        yield 'ohne @' => ['kein-at-zeichen'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('identifiersThatNameNobody')]
    public function testIdentifiersThatNameNobodyAreRejected(string $identifier): void
    {
        // Ein Konto mit leerer Adresse darf ueber keine dieser Kennungen gefunden werden.
        $this->create('');

        $this->expectException(UserNotFoundException::class);
        $this->provider->loadUserByIdentifier($identifier);
    }

    public function testRefreshReloadsByPrimaryKey(): void
    {
        $user = $this->create(null);

        $this->entityManager->clear();

        self::assertSame($user->getId(), $this->provider->refreshUser($user)->getId());
    }

    /**
     * Konto ohne Adresse, dessen Handle nie gespeichert wurde (Altkonten vor
     * diesem Zweig): Erst getUserIdentifier() auf dem Sitzungs-Objekt erzeugt
     * ihn. refreshUser() muss genau diesen Handle uebernehmen und speichern,
     * sonst saehe Symfony zwei Kennungen und meldete ab.
     */
    public function testRefreshKeepsAndStoresAHandleThatWasNeverSaved(): void
    {
        $user = (new User())
            ->setUsername('provider-'.bin2hex(random_bytes(4)))
            ->setEmail(null)
            ->setStravaId((string) random_int(10_000_000, 99_999_999));

        $this->entityManager->persist($user);
        $this->entityManager->flush();
        $this->created[] = $user;
        self::assertNull($user->getWebauthnUserHandle());

        $this->entityManager->clear();

        // Kennung des Sitzungs-Objekts, Handle nur im Speicher.
        $identifier = $user->getUserIdentifier();

        $refreshed = $this->provider->refreshUser($user);
        self::assertInstanceOf(User::class, $refreshed);
        self::assertNotSame($user, $refreshed);
        self::assertSame($identifier, $refreshed->getUserIdentifier(), 'Sitzungs-Objekt und frisch geladenes Konto tragen dieselbe Kennung');

        $this->entityManager->clear();
        $stored = $this->entityManager->find(User::class, $user->getId());
        self::assertInstanceOf(User::class, $stored);
        self::assertSame($user->getWebauthnUserHandle(), $stored->getWebauthnUserHandle(), 'Handle steht in der Datenbank');
        self::assertSame($user->getId(), $this->load($identifier)->getId(), 'Konto ist ueber die Kennung wieder auffindbar');
    }

    private function load(string $identifier): User
    {
        $user = $this->provider->loadUserByIdentifier($identifier);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function create(?string $email): User
    {
        $user = (new User())
            ->setUsername('provider-'.bin2hex(random_bytes(4)))
            ->setEmail($email)
            ->setStravaId((string) random_int(10_000_000, 99_999_999));

        // Wie die Anmeldung ueber Strava: Handle gespeichert, bevor die Kennung gilt.
        $user->getUserIdentifier();

        $this->entityManager->persist($user);
        $this->entityManager->flush();
        $this->created[] = $user;

        return $user;
    }
}
