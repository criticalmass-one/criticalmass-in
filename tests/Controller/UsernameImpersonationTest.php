<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Entity\User;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * F36: Jedes Konto konnte sich per /profile/username den Namen eines anderen
 * geben, etwa den des Betreibers, und in dessen Namen schreiben.
 */
class UsernameImpersonationTest extends AbstractControllerTestCase
{
    private const string USER = 'testuser@criticalmass.in';

    private ?string $originalUsername = null;
    private ?string $originalColor = null;

    protected function tearDown(): void
    {
        if (null !== $this->originalUsername) {
            $em = static::getContainer()->get('doctrine')->getManager();
            $em->clear();
            $user = $em->getRepository(User::class)->findOneBy(['email' => self::USER]);
            $user->setUsername($this->originalUsername)->setColor((string) $this->originalColor);
            $em->flush();
            $this->originalUsername = null;
        }

        parent::tearDown();
    }

    private function submitUsername(KernelBrowser $client, string $username): void
    {
        $crawler = $client->request('GET', '/profile/username');
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('form[name="username"]')->form();
        $form['username[username]'] = $username;
        $client->submit($form);
    }

    private function currentUsername(): ?string
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $em->clear();

        return $em->getRepository(User::class)->findOneBy(['email' => self::USER])?->getUsername();
    }

    private function client(): KernelBrowser
    {
        $client = static::createClient();
        $this->loginAs($client, self::USER);
        $this->originalUsername = $this->getUser(self::USER)->getUsername();
        $this->originalColor = $this->getUser(self::USER)->getColor();

        static::getContainer()->get('limiter.username_change')->create('user-' . $this->getUser(self::USER)->getId())->reset();

        return $client;
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function foreignNames(): iterable
    {
        yield 'genau' => ['cyclist'];
        yield 'andere Schreibung' => ['CYCLIST'];
        yield 'Vollbreite' => ['ｃｙｃｌｉｓｔ'];
        yield 'Satzzeichen' => ['cy.clist'];
        yield 'Kyrillisch' => ["cycl\u{0456}st"];
        yield 'grosses I statt l' => ['cycIist'];
        yield 'Ziffer statt l' => ['cyc1ist'];
        yield 'unsichtbares Hangul-Fuellzeichen' => ["cyclist\u{3164}"];
        yield 'reserviert' => ['Admin'];
        yield 'reserviert mit Ersatzzeichen' => ['Adrnin'];
        yield 'reserviert mit Ziffer' => ['m0derator'];
        yield 'Plattform mit Zusatz' => ['criticalmass-in-official'];
        yield 'Plattform' => ['criticalmass.in Team'];
        yield 'kyrillische Grossbuchstaben' => ["\u{422}\u{415}\u{410}\u{41C}"];
        yield 'zu lang' => [str_repeat('a', 256)];
        yield 'leer' => [''];
        yield 'Adresse' => ['https://example.org/'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('foreignNames')]
    public function testForeignOrReservedNameIsRejected(string $username): void
    {
        $client = $this->client();

        $this->submitUsername($client, $username);

        self::assertResponseIsSuccessful();
        self::assertSame('testuser', $this->currentUsername());
    }

    public function testFreeNameIsAccepted(): void
    {
        $client = $this->client();
        $name = 'Radlerin ' . bin2hex(random_bytes(3));

        $this->submitUsername($client, $name);

        self::assertResponseRedirects();
        self::assertSame($name, $this->currentUsername());
    }

    public function testChangingCaseOfOwnNameIsAccepted(): void
    {
        $client = $this->client();

        $this->submitUsername($client, 'TestUser');

        self::assertResponseRedirects();
        self::assertSame('TestUser', $this->currentUsername());
    }

    public function testNamesWithInvisibleCharactersAreRejected(): void
    {
        $client = $this->client();

        $this->submitUsername($client, "Rad\u{202E}nimda");

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('enthält unsichtbare Zeichen', (string) $client->getResponse()->getContent());
        self::assertSame('testuser', $this->currentUsername());
    }

    private function store(string $username): void
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $em->getRepository(User::class)->findOneBy(['email' => self::USER])->setUsername($username);
        $em->flush();
    }

    public function testAnotherSpellingOfTheOwnNameMustNotShowAReservedWord(): void
    {
        $client = $this->client();
        $this->store('theadmin');

        $this->submitUsername($client, 'The Admin');

        self::assertResponseIsSuccessful();
        self::assertSame('theadmin', $this->currentUsername());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function formerlyAllowedNames(): iterable
    {
        yield 'reserviert' => ['Admin'];
        yield 'vergeben' => ['cyclist'];
        yield 'Adresse' => ['https://example.org'];
        yield 'Schreibrichtung' => ["Rad\u{202E}nimda"];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('formerlyAllowedNames')]
    public function testAnOldNameDoesNotBlockTheRestOfTheProfile(string $username): void
    {
        $client = $this->client();
        $this->store($username);
        $color = '#' . bin2hex(random_bytes(3));

        $crawler = $client->request('GET', '/profile/color');
        $client->submit($crawler->filter('form[name="profile_color"]')->form(), ['profile_color[color]' => $color]);

        self::assertResponseIsSuccessful();
        self::assertSame($color, $this->currentColor());
        self::assertSame($username, $this->currentUsername());
    }

    private function currentColor(): ?string
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $em->clear();

        return $em->getRepository(User::class)->findOneBy(['email' => self::USER])?->getColor();
    }

    public function testOnlyRealColorsAreSaved(): void
    {
        $client = $this->client();
        $crawler = $client->request('GET', '/profile/color');
        $form = $crawler->filter('form[name="profile_color"]')->form();
        $client->submit($form, ['profile_color[color]' => '#12ab34']);

        foreach (['#-f-f-f', '#12ab3', 'rot', ''] as $color) {
            $client->submit($form, ['profile_color[color]' => $color]);

            self::assertResponseIsSuccessful();
            self::assertSame('#12ab34', $this->currentColor(), $color);
        }
    }

    public function testTheNumberOfChangesIsLimited(): void
    {
        $client = $this->client();
        $limiter = static::getContainer()->get('limiter.username_change')->create('user-' . $this->getUser(self::USER)->getId());
        self::assertTrue($limiter->consume(20)->isAccepted());

        $this->submitUsername($client, 'Radlerin ' . bin2hex(random_bytes(3)));

        self::assertResponseStatusCodeSame(429);
        self::assertTrue($client->getResponse()->headers->has('Retry-After'));
        self::assertStringContainsString('Zu viele Änderungen', (string) $client->getResponse()->getContent());
        self::assertSame('testuser', $this->currentUsername());

        $limiter->reset();
    }

    public function testChangesWaitForAnotherAccountTakingAName(): void
    {
        $client = $this->client();
        $crawler = $client->request('GET', '/profile/username');
        $form = $crawler->filter('form[name="username"]')->form(['username[username]' => 'Radlerin ' . bin2hex(random_bytes(3))]);

        $client->disableReboot();
        $own = static::getContainer()->get('doctrine')->getConnection();
        $second = DriverManager::getConnection($own->getParams());
        $second->beginTransaction();
        $second->executeStatement("SELECT pg_advisory_xact_lock(hashtextextended('app_user.username', 0))");
        $own->executeStatement("SET lock_timeout = '200ms'");
        $client->catchExceptions(false);

        try {
            $this->expectException(DriverException::class);
            $client->submit($form);
        } finally {
            $second->close();
            $own->executeStatement('RESET lock_timeout');
        }
    }
}
