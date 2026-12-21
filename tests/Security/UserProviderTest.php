<?php declare(strict_types=1);

namespace Tests\Security;

use App\Entity\User;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use HWI\Bundle\OAuthBundle\OAuth\ResourceOwnerInterface;
use HWI\Bundle\OAuthBundle\OAuth\Response\PathUserResponse;
use HWI\Bundle\OAuthBundle\Security\Core\User\OAuthAwareUserProviderInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * Die Anmeldung muss finden, wer gemeint ist — auch bei anderer Schreibung.
 *
 * MySQL vergleicht Text ueber die Kollation schreibungsblind, PostgreSQL nicht.
 * Ohne die schreibungsblinde Suche kaeme nach dem Plattformwechsel niemand mehr
 * hinein, der seinen Namen anders schreibt als er gespeichert ist; auf der
 * Produktion tragen 3981 von 21140 Benutzernamen Grossbuchstaben.
 *
 * Genauso wichtig ist die Gegenrichtung: Sobald zwei Konten sich nur in der
 * Schreibung unterscheiden, darf die Anmeldung nicht raten.
 */
class UserProviderTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    /** @var UserProviderInterface<User> */
    private UserProviderInterface $provider;

    /** @var list<int> */
    private array $angelegte = [];

    protected function setUp(): void
    {
        self::bootKernel();

        $this->entityManager = static::getContainer()->get('doctrine')->getManager();

        $provider = static::getContainer()->get('App\Security\UserProvider\UserProvider');
        self::assertInstanceOf(UserProviderInterface::class, $provider);
        $this->provider = $provider;
    }

    protected function tearDown(): void
    {
        foreach ($this->angelegte as $id) {
            $user = $this->entityManager->find(User::class, $id);

            if ($user instanceof User) {
                $this->entityManager->remove($user);
            }
        }

        $this->entityManager->flush();
        $this->angelegte = [];

        parent::tearDown();
    }

    private function nurAufPostgreSql(): void
    {
        $plattform = $this->entityManager->getConnection()->getDatabasePlatform();

        if (!$plattform instanceof PostgreSQLPlatform) {
            self::markTestSkipped(
                'Nur unter PostgreSQL aussagekraeftig: MySQL vergleicht Text ueber die Kollation '
                . 'ohnehin schreibungsblind und entscheidet die Mehrdeutigkeit selbst.'
            );
        }
    }

    private function anlegen(string $username): User
    {
        $user = (new User())
            ->setUsername($username)
            ->setEmail($username . '@beispiel.test');
        $user->setEnabled(true);

        $this->entityManager->persist($user);
        $this->entityManager->flush();

        $this->angelegte[] = (int) $user->getId();

        return $user;
    }

    public function testExactSpellingIsFound(): void
    {
        $user = $this->provider->loadUserByIdentifier('testuser');

        self::assertInstanceOf(User::class, $user);
        self::assertSame('testuser', $user->getUsername());
    }

    public function testDifferentSpellingIsFoundToo(): void
    {
        foreach (['TestUser', 'TESTUSER', 'tEsTuSeR'] as $schreibweise) {
            $user = $this->provider->loadUserByIdentifier($schreibweise);

            self::assertInstanceOf(User::class, $user);
            self::assertSame('testuser', $user->getUsername(), sprintf('"%s" fuehrt zum Konto "testuser".', $schreibweise));
        }
    }

    public function testUnknownIdentifierIsStillRejected(): void
    {
        $this->expectException(UserNotFoundException::class);

        $this->provider->loadUserByIdentifier('gibtesnicht' . uniqid());
    }

    /**
     * Nur unter PostgreSQL eine Aussage: Dort ist der erste, genaue Vergleich
     * wirklich genau. Unter MySQL vergleicht schon findOneBy ueber die
     * Kollation schreibungsblind — dort loest die Datenbank die Mehrdeutigkeit
     * seit jeher selbst auf, willkuerlich und unabhaengig von dieser Klasse.
     */
    public function testExactMatchWinsOverASpellingVariant(): void
    {
        $this->nurAufPostgreSql();

        $this->anlegen('Doppelgaenger');
        $this->anlegen('doppelgaenger');

        foreach (['Doppelgaenger', 'doppelgaenger'] as $schreibweise) {
            $gefunden = $this->provider->loadUserByIdentifier($schreibweise);

            self::assertInstanceOf(User::class, $gefunden);
            self::assertSame($schreibweise, $gefunden->getUsername(), 'Der genaue Treffer hat Vorrang.');
        }
    }

    /**
     * Gibt es zwei Schreibvarianten und keinen genauen Treffer, ist nicht
     * entschieden, wer gemeint ist. Dann darf niemand hinein.
     *
     * Ebenfalls nur unter PostgreSQL pruefbar, aus demselben Grund.
     */
    public function testAmbiguousSpellingLetsNobodyIn(): void
    {
        $this->nurAufPostgreSql();

        $this->anlegen('Zwilling');
        $this->anlegen('zwilling');

        $this->expectException(UserNotFoundException::class);

        $this->provider->loadUserByIdentifier('ZWILLING');
    }

    private function oauthResponse(string $service, string $providerId, ?string $nickname, ?string $email): PathUserResponse
    {
        $owner = $this->createStub(ResourceOwnerInterface::class);
        $owner->method('getName')->willReturn($service);
        $response = $this->createStub(PathUserResponse::class);
        $response->method('getResourceOwner')->willReturn($owner);
        $response->method('getUserIdentifier')->willReturn($providerId);
        $response->method('getNickname')->willReturn($nickname);
        $response->method('getEmail')->willReturn($email);

        return $response;
    }

    private function signInViaOAuth(PathUserResponse $response): User
    {
        self::assertInstanceOf(OAuthAwareUserProviderInterface::class, $this->provider);
        $user = $this->provider->loadUserByOAuthUserResponse($response);
        self::assertInstanceOf(User::class, $user);
        $this->angelegte[] = (int) $user->getId();

        return $user;
    }

    /**
     * Fund F37, Entscheidung vom 21.12.2026: Ueber Facebook entstehen wieder
     * neue Konten, und zwar mit der Facebook-Adresse (als bestaetigt
     * angenommen, siehe UserProvider::EMAIL_TRUSTED_RESOURCE_OWNERS) —
     * gespeichert so, wie der Anmeldelink sie sucht.
     */
    public function testNewFacebookAccountAdoptsAFreeAddress(): void
    {
        $facebookId = 'fb-' . bin2hex(random_bytes(6));
        $local = 'frei-' . bin2hex(random_bytes(4));
        $user = $this->signInViaOAuth($this->oauthResponse('facebook', $facebookId, 'Rad Fahrerin ' . $local, '  ' . strtoupper($local) . '@Beispiel.TEST '));

        self::assertNotNull($user->getId());
        self::assertSame($facebookId, $user->getFacebookId());
        self::assertSame($local . '@beispiel.test', $user->getEmail());
        self::assertTrue($user->hasMailLogin());
        self::assertSame($local . '@beispiel.test', $user->getUserIdentifier());
        self::assertSame('Rad Fahrerin ' . $local, $user->getUsername());
        self::assertTrue($user->isEnabled());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function takenAddresses(): iterable
    {
        yield 'gleiche Schreibweise' => ['admin@criticalmass.in'];
        yield 'andere Schreibweise' => ['Admin@CriticalMass.in'];
        yield 'mit Leerraum' => [' ADMIN@criticalmass.in '];
    }

    /**
     * Traegt ein anderes Konto die Adresse schon (in irgendeiner Schreibweise),
     * entsteht ein eigenes Konto ohne Adresse. Der Facebook-Login landet nie im
     * fremden Konto, und das fremde Konto wird nicht angefasst.
     */
    #[DataProvider('takenAddresses')]
    public function testNewFacebookAccountWithATakenAddressGetsNoAddress(string $email): void
    {
        $facebookId = 'fb-' . bin2hex(random_bytes(6));
        $user = $this->signInViaOAuth($this->oauthResponse('facebook', $facebookId, 'Neues Konto ' . bin2hex(random_bytes(3)), $email));

        $admin = $this->entityManager->getRepository(User::class)->findOneBy(['email' => 'admin@criticalmass.in']);
        self::assertInstanceOf(User::class, $admin);
        self::assertNotSame($admin->getId(), $user->getId(), 'Nie im fremden Konto');
        self::assertNull($admin->getFacebookId(), 'Das fremde Konto bleibt unverknuepft.');

        self::assertNull($user->getEmail());
        self::assertFalse($user->hasMailLogin());
        self::assertNotNull($user->getWebauthnUserHandle());
        self::assertSame(User::ACCOUNT_IDENTIFIER_PREFIX . $user->getWebauthnUserHandle(), $user->getUserIdentifier());

        // Der Handle steht in der Datenbank, nicht nur im Objekt.
        $this->entityManager->clear();
        $stored = $this->entityManager->find(User::class, $user->getId());
        self::assertInstanceOf(User::class, $stored);
        self::assertSame($user->getWebauthnUserHandle(), $stored->getWebauthnUserHandle());
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function unusableAddresses(): iterable
    {
        yield 'keine' => [null];
        yield 'leer' => [''];
        yield 'ohne @' => ['kein-at-zeichen'];
        yield 'ungueltig' => ['zwei@@beispiel.test'];
    }

    #[DataProvider('unusableAddresses')]
    public function testNewFacebookAccountWithoutUsableAddressGetsNone(?string $email): void
    {
        $user = $this->signInViaOAuth($this->oauthResponse('facebook', 'fb-' . bin2hex(random_bytes(6)), null, $email));

        self::assertNull($user->getEmail());
        self::assertNotNull($user->getWebauthnUserHandle());
        self::assertSame(User::DEFAULT_USERNAME, $user->getUsername());
    }

    /**
     * Strava liefert keine Adresse; kaeme doch eine, waere ihr Status unbekannt.
     */
    public function testNewStravaAccountGetsNoAddress(): void
    {
        $stravaId = (string) random_int(10_000_000, 99_999_999);
        $email = 'strava-' . $stravaId . '@beispiel.test';
        $user = $this->signInViaOAuth($this->oauthResponse('strava', $stravaId, 'strava-' . $stravaId, $email));

        self::assertSame($stravaId, $user->getStravaId());
        self::assertNull($user->getEmail());
        self::assertFalse($user->hasMailLogin());
        self::assertNotNull($user->getWebauthnUserHandle());
        self::assertSame('strava-' . $stravaId, $user->getUsername());
    }

    /**
     * Fund F36: Der Name des Anbieters darf kein bestehendes Konto, keine
     * Funktion und nicht die Plattform nachahmen.
     *
     * @return iterable<string, array{string}>
     */
    public static function impersonatingNicknames(): iterable
    {
        yield 'Funktion' => ['ADMIN'];
        yield 'bestehendes Konto, andere Schreibweise' => ['Test User'];
        yield 'verwechselbare Zeichen' => ['tеstuser']; // kyrillisches „е“
        yield 'Plattform' => ['Critical Mass.in'];
        yield 'URL' => ['https://beispiel.test'];
        // Spalte varchar(255): sonst ein 500er beim Flush.
        yield 'zu lang' => [str_repeat('a', 256)];
    }

    /**
     * Gegenprobe zur Laengengrenze: genau 255 Zeichen passen in die Spalte.
     */
    public function testOAuthNicknameWithMaximumLengthIsKept(): void
    {
        $nickname = substr('Lang' . bin2hex(random_bytes(8)) . str_repeat('x', 255), 0, 255);
        $user = $this->signInViaOAuth($this->oauthResponse('facebook', 'fb-' . bin2hex(random_bytes(6)), $nickname, null));

        self::assertSame($nickname, $user->getUsername());
    }

    #[DataProvider('impersonatingNicknames')]
    public function testOAuthNicknameCannotImpersonate(string $nickname): void
    {
        $user = $this->signInViaOAuth($this->oauthResponse('facebook', 'fb-' . bin2hex(random_bytes(6)), $nickname, null));

        self::assertSame(User::DEFAULT_USERNAME, $user->getUsername());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function emptyProviderIds(): iterable
    {
        yield 'leer' => [''];
        yield 'nur Leerraum' => ['   '];
    }

    #[DataProvider('emptyProviderIds')]
    public function testOAuthLoginWithoutProviderIdIsRejected(string $providerId): void
    {
        self::assertInstanceOf(OAuthAwareUserProviderInterface::class, $this->provider);

        $this->expectException(UserNotFoundException::class);
        $this->provider->loadUserByOAuthUserResponse($this->oauthResponse('facebook', $providerId, 'Niemand', null));
    }

    public function testOAuthLoginStillFindsALinkedAccount(): void
    {
        $facebookId = 'fb-' . bin2hex(random_bytes(6));
        $user = $this->anlegen('verknuepft' . bin2hex(random_bytes(3)));
        $user->setFacebookId($facebookId);
        self::getContainer()->get('doctrine')->getManager()->flush();

        $owner = $this->createStub(ResourceOwnerInterface::class);
        $owner->method('getName')->willReturn('facebook');
        $response = $this->createStub(PathUserResponse::class);
        $response->method('getResourceOwner')->willReturn($owner);
        $response->method('getUserIdentifier')->willReturn($facebookId);
        $response->method('getEmail')->willReturn('andere@beispiel.test');

        self::assertInstanceOf(OAuthAwareUserProviderInterface::class, $this->provider);
        $found = $this->provider->loadUserByOAuthUserResponse($response);

        self::assertInstanceOf(User::class, $found);
        self::assertSame($user->getId(), $found->getId());
        self::assertSame($user->getEmail(), $found->getEmail(), 'Die Adresse des Anbieters ueberschreibt nichts.');
    }
}
