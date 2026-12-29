<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Entity\User;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * F36: Jedes Konto konnte sich per /profile/username den Namen eines anderen
 * geben, etwa den des Betreibers, und in dessen Namen schreiben.
 */
class UsernameImpersonationTest extends AbstractControllerTestCase
{
    private const string USER = 'testuser@criticalmass.in';

    private ?string $originalUsername = null;

    protected function tearDown(): void
    {
        if (null !== $this->originalUsername) {
            $em = static::getContainer()->get('doctrine')->getManager();
            $em->clear();
            $user = $em->getRepository(User::class)->findOneBy(['email' => self::USER]);
            $user->setUsername($this->originalUsername);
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
}
