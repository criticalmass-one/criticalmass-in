<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Criticalmass\Captcha\CaptchaInterface;
use App\Entity\User;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mime\Email;

/**
 * Ein Konto entsteht erst mit dem Klick auf den Link aus der Mail.
 */
final class AccountCreationTest extends AbstractControllerTestCase
{
    private KernelBrowser $client;
    private string $email;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // Ohne disableReboot() baute der naechste Request den Container neu.
        $this->client->disableReboot();
        $this->email = sprintf('neu-%s@example.org', bin2hex(random_bytes(6)));

        // Der Ratenbegrenzer ueberdauert einen Testlauf.
        self::getContainer()->get('cache.rate_limiter')->clear();
        self::getContainer()->set(CaptchaInterface::class, new class implements CaptchaInterface {
            public function checkCaptcha(Request $request): bool
            {
                return true;
            }
        });
    }

    protected function tearDown(): void
    {
        $em = self::getContainer()->get('doctrine')->getManager();
        $em->clear();

        foreach ($this->accounts($this->email) as $user) {
            $em->remove($user);
        }

        $em->flush();

        parent::tearDown();
    }

    public function testSubmittingTheFormSendsAMailButCreatesNoAccount(): void
    {
        $this->requestLink($this->email);

        self::assertCount(0, $this->accounts($this->email));
    }

    public function testOpeningTheLinkCreatesAnEnabledAccountAndSignsIn(): void
    {
        $this->consumeLoginLink($this->client, $this->requestLink($this->email));

        self::assertResponseRedirects();
        $accounts = $this->accounts($this->email);
        self::assertCount(1, $accounts);
        self::assertTrue($accounts[0]->isEnabled());
        self::assertNotNull($accounts[0]->getLastLogin());
        self::assertSame(User::DEFAULT_USERNAME, $accounts[0]->getUsername());

        $this->client->request('GET', '/profile/');
        self::assertResponseIsSuccessful();
    }

    public function testOpeningTheLinkTwiceKeepsOneAccount(): void
    {
        $link = $this->requestLink($this->email);

        $this->consumeLoginLink($this->client, $link);
        $this->client->getCookieJar()->clear();
        $this->consumeLoginLink($this->client, $link);

        self::assertCount(1, $this->accounts($this->email));
    }

    public function testAForgedLinkCreatesNoAccount(): void
    {
        $other = 'fremd-'.$this->email;
        $link = str_replace($this->email, $other, $this->requestLink($this->email), $replaced);
        self::assertSame(1, $replaced, 'der Link traegt die Adresse');

        $this->consumeLoginLink($this->client, $link);

        self::assertCount(0, $this->accounts($other));
        self::assertCount(0, $this->accounts($this->email));
        $this->client->request('GET', '/profile/');
        self::assertFalse($this->client->getResponse()->isSuccessful());
    }

    public function testAnExpiredLinkCreatesNoAccount(): void
    {
        $handler = self::getContainer()->get('security.authenticator.login_link_handler.main');
        $link = $handler->createLoginLink(User::forEmail($this->email), null, -60)->getUrl();

        // Gar nicht erst die Bestaetigungsseite, sondern zurueck zur Anmeldung.
        $this->client->request('GET', $link);
        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-danger', 'abgelaufen');

        self::assertCount(0, $this->accounts($this->email));
    }

    public function testAnExpiredLinkIsRejectedEvenWhenPostedDirectly(): void
    {
        $handler = self::getContainer()->get('security.authenticator.login_link_handler.main');
        $valid = $handler->createLoginLink(User::forEmail($this->email))->getUrl();
        $expired = $handler->createLoginLink(User::forEmail($this->email), null, -60)->getUrl();

        // Das Formular einer gueltigen Seite, abgeschickt mit den Feldern des abgelaufenen Links.
        $form = $this->client->request('GET', $valid)->selectButton('Anmelden')->form();
        parse_str((string) parse_url($expired, \PHP_URL_QUERY), $fields);
        foreach ($fields as $name => $value) {
            $form[$name] = $value;
        }
        $this->client->submit($form);

        self::assertCount(0, $this->accounts($this->email));
        $this->client->request('GET', '/profile/');
        self::assertFalse($this->client->getResponse()->isSuccessful());
    }

    public function testSigningInEnablesAnExistingAccount(): void
    {
        $em = self::getContainer()->get('doctrine')->getManager();
        $em->persist(User::forEmail($this->email));
        $em->flush();

        $this->consumeLoginLink($this->client, $this->requestLink($this->email));

        $accounts = $this->accounts($this->email);
        self::assertCount(1, $accounts);
        self::assertTrue($accounts[0]->isEnabled());
    }

    private function requestLink(string $email): string
    {
        $crawler = $this->client->request('GET', '/login');
        $form = $crawler->filter('input[name="login[email]"]')->closest('form')->form();
        $form['login[email]'] = $email;
        $this->client->submit($form);

        self::assertResponseIsSuccessful();
        self::assertEmailCount(1);
        $mail = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $mail);
        self::assertEmailAddressContains($mail, 'To', $email);
        self::assertSame(1, preg_match('~href="([^"]*/login_check[^"]*)"~', (string) $mail->getHtmlBody(), $match));

        return html_entity_decode($match[1]);
    }

    /**
     * @return list<User>
     */
    private function accounts(string $email): array
    {
        $em = self::getContainer()->get('doctrine')->getManager();
        $em->clear();

        return $em->getRepository(User::class)->findBy(['email' => $email]);
    }
}
