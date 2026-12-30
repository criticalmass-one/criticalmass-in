<?php declare(strict_types=1);

namespace Tests\Security;

use App\Criticalmass\Captcha\CaptchaInterface;
use App\Entity\User;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Mime\Email;
use Tests\Controller\AbstractControllerTestCase;

/**
 * Konten, die per Facebook oder Strava ohne E-Mail-Adresse entstanden sind (Prod
 * 21.12.2026: 57 Strava-Konten), kamen unter Symfony 8 nicht mehr hinein:
 * User::getUserIdentifier() lieferte '' und Symfony warf „Empty user identifier“.
 * Seit #1661 fordert der Mitgliederbereich genau diese Konten auf, einen Passkey
 * oder eine Adresse zu hinterlegen — das muss also gehen.
 */
final class OAuthLoginWithoutEmailTest extends AbstractControllerTestCase
{
    private string $providerId;

    /**
     * Adresse, die der Facebook-Mock liefert; null heisst: keine.
     */
    private ?string $facebookEmail = null;
    private ?string $facebookName = null;

    protected function setUp(): void
    {
        $this->providerId = (string) random_int(10_000_000, 99_999_999);
    }

    protected function tearDown(): void
    {
        $ids = array_map(static fn (User $user): ?int => $user->getId(), [...$this->accounts('stravaId'), ...$this->accounts('facebookId')]);
        $em = self::getContainer()->get('doctrine')->getManager();
        $em->clear();

        foreach ($ids as $id) {
            $em->remove($em->find(User::class, $id));
        }

        $em->flush();

        parent::tearDown();
    }

    /**
     * Neue Konten ueber Strava entstehen wieder (F37, Entscheidung vom
     * 21.12.2026), und zwar ohne Adresse. Sie melden sich mit der Ersatzkennung
     * an und sehen sofort den Hinweis aus #1661.
     */
    public function testNewStravaAccountWithoutEmailSignsInAndSeesTheHint(): void
    {
        $client = $this->client();
        self::assertCount(0, $this->accounts('stravaId'));

        $this->signInVia($client, 'strava');

        $accounts = $this->accounts('stravaId');
        self::assertCount(1, $accounts, 'Genau ein neues Konto');
        self::assertNull($accounts[0]->getEmail());
        self::assertTrue($accounts[0]->isEnabled());
        self::assertSame(User::DEFAULT_USERNAME, $accounts[0]->getUsername(), 'Strava liefert keinen Nickname.');
        self::assertNotNull($accounts[0]->getWebauthnUserHandle(), 'Der Handle steht vor der Anmeldung in der Datenbank.');

        $crawler = $client->request('GET', '/profile/');
        self::assertResponseIsSuccessful();
        $hint = $crawler->filter('#oauth-migration-hint');
        self::assertCount(1, $hint);
        self::assertCount(1, $hint->selectLink('Passkey einrichten'));
        self::assertCount(1, $hint->selectLink('E-Mail-Adresse hinterlegen'));

        // Eine zweite Anmeldung findet dasselbe Konto.
        $this->signInVia($this->client(), 'strava');
        self::assertCount(1, $this->accounts('stravaId'), 'Kein zweites Konto');
    }

    /**
     * Der Kernfall von F37 ueber den echten Weg (FacebookResourceOwner, Pfad
     * `email`): Ein neues Facebook-Konto uebernimmt die freie Adresse
     * normalisiert, meldet sich mit ihr als Kennung an und bleibt angemeldet.
     */
    public function testNewFacebookAccountAdoptsAFreeAddressAndSignsIn(): void
    {
        $this->facebookEmail = sprintf(' Neu-%s@Beispiel.TEST ', $this->providerId);
        $expected = sprintf('neu-%s@beispiel.test', $this->providerId);

        $client = $this->client();
        self::assertCount(0, $this->accounts('facebookId'));

        $this->signInVia($client, 'facebook');

        $accounts = $this->accounts('facebookId');
        self::assertCount(1, $accounts, 'Genau ein neues Konto');
        self::assertSame($expected, $accounts[0]->getEmail());
        self::assertSame($expected, $accounts[0]->getUserIdentifier());
        self::assertSame('Rad Fahrerin '.$this->providerId, $accounts[0]->getUsername());

        $client->request('GET', '/profile/');
        self::assertResponseIsSuccessful();
        $token = self::getContainer()->get('security.token_storage')->getToken();
        self::assertNotNull($token);
        self::assertSame($expected, $token->getUserIdentifier());

        // Die Sitzung traegt ueber mehrere Aufrufe.
        $client->request('GET', '/profile/');
        self::assertResponseIsSuccessful();

        // Eine zweite Anmeldung findet dasselbe Konto.
        $this->signInVia($this->client(), 'facebook');
        self::assertCount(1, $this->accounts('facebookId'), 'Kein zweites Konto');
    }

    public function testANameWithDirectionalCharactersIsNotAdopted(): void
    {
        $this->facebookName = "Rad\u{202E}nimda ".$this->providerId;

        $this->signInVia($this->client(), 'facebook');

        $accounts = $this->accounts('facebookId');
        self::assertCount(1, $accounts);
        self::assertSame(User::DEFAULT_USERNAME, $accounts[0]->getUsername());
    }

    /**
     * Gegenprobe: Traegt schon ein Konto die Adresse (andere Schreibweise),
     * entsteht ein eigenes Konto ohne Adresse, und das fremde bleibt unberuehrt.
     */
    public function testNewFacebookAccountWithATakenAddressGetsNoneAndLeavesTheOwnerAlone(): void
    {
        $this->facebookEmail = 'Admin@CriticalMass.in';

        $client = $this->client();
        $this->signInVia($client, 'facebook');

        $accounts = $this->accounts('facebookId');
        self::assertCount(1, $accounts);
        self::assertNull($accounts[0]->getEmail());
        self::assertNotNull($accounts[0]->getWebauthnUserHandle());

        $admin = self::getContainer()->get('doctrine')->getManager()->getRepository(User::class)->findOneBy(['email' => 'admin@criticalmass.in']);
        self::assertInstanceOf(User::class, $admin);
        self::assertNotSame($admin->getId(), $accounts[0]->getId(), 'Nie im fremden Konto');
        self::assertNull($admin->getFacebookId(), 'Das fremde Konto bleibt unverknuepft.');

        $client->request('GET', '/profile/');
        self::assertResponseIsSuccessful();
        $token = self::getContainer()->get('security.token_storage')->getToken();
        self::assertNotNull($token);
        self::assertSame($accounts[0]->getUserIdentifier(), $token->getUserIdentifier());
    }

    public function testStravaAccountWithoutEmailSignsInAndSeesTheHint(): void
    {
        $this->createAccount('stravaId');
        $client = $this->client();
        $this->signInVia($client, 'strava');

        $accounts = $this->accounts('stravaId');
        self::assertCount(1, $accounts);
        self::assertNull($accounts[0]->getEmail());
        self::assertNotNull($accounts[0]->getWebauthnUserHandle(), 'Der Handle steht vor der Anmeldung in der Datenbank.');

        $crawler = $client->request('GET', '/profile/');
        self::assertResponseIsSuccessful();
        $hint = $crawler->filter('#oauth-migration-hint');
        self::assertCount(1, $hint);
        self::assertCount(1, $hint->selectLink('Passkey einrichten'));
        self::assertCount(1, $hint->selectLink('E-Mail-Adresse hinterlegen'));

        // Die Sitzung traegt ueber mehrere Aufrufe (Auffrischen ueber den Provider).
        $client->request('GET', '/profile/');
        self::assertResponseIsSuccessful();

        // Die Ersatzkennung erscheint nirgends auf der Seite.
        self::assertStringNotContainsString((string) $accounts[0]->getWebauthnUserHandle(), (string) $client->getResponse()->getContent());
    }

    public function testExistingStravaAccountWithoutEmailSignsInAgain(): void
    {
        $this->createAccount('stravaId');

        $client = $this->client();
        $this->signInVia($client, 'strava');

        self::assertCount(1, $this->accounts('stravaId'), 'Kein zweites Konto');
        $client->request('GET', '/profile/');
        self::assertResponseIsSuccessful();
    }

    public function testExistingFacebookAccountWithoutEmailSignsIn(): void
    {
        $this->createAccount('facebookId');

        $client = $this->client();
        $this->signInVia($client, 'facebook');

        self::assertCount(1, $this->accounts('facebookId'));
        $crawler = $client->request('GET', '/profile/');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Facebook', $crawler->filter('#oauth-migration-hint')->text());
    }

    public function testRememberMeCookieWorksForAnAccountWithoutEmail(): void
    {
        $this->createAccount('stravaId');
        $client = $this->client();
        $this->signInVia($client, 'strava', remember: true);

        $cookie = $client->getCookieJar()->get('REMEMBERME');
        self::assertInstanceOf(Cookie::class, $cookie);

        $client->getCookieJar()->clear();
        $client->getCookieJar()->set($cookie);
        $client->request('GET', '/profile/');
        self::assertResponseIsSuccessful('Das Cookie allein meldet an.');
    }

    public function testAccountWithoutEmailCanRequestPasskeyRegistrationOptions(): void
    {
        $this->createAccount('stravaId');
        $client = $this->client();
        $this->signInVia($client, 'strava');

        $client->request('POST', '/passkey/register/options', [], [], ['CONTENT_TYPE' => 'application/json'], '{}');
        self::assertResponseIsSuccessful();

        $options = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        $user = $this->accounts('stravaId')[0];

        self::assertSame($user->getUserIdentifier(), $options['user']['name']);
        self::assertSame($user->getWebauthnUserHandle(), $this->base64UrlDecode($options['user']['id']));
    }

    public function testAccountWithoutEmailCanAddAnAddressAndStaysSignedIn(): void
    {
        $this->createAccount('stravaId');
        $client = $this->client();
        $this->signInVia($client, 'strava');
        $newEmail = sprintf('strava-%s@example.org', $this->providerId);

        $crawler = $client->request('GET', '/profile/email');
        self::assertResponseIsSuccessful();
        $client->submit($crawler->selectButton('Speichern')->form(['user_email[email]' => $newEmail]));
        self::assertResponseRedirects('/profile/');

        $message = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $message);
        self::assertSame(1, preg_match('#https?://[^/"]+(/profile/email/confirm/[0-9a-f]{64})#', (string) $message->getHtmlBody(), $match));

        $crawler = $client->request('GET', $match[1]);
        self::assertResponseIsSuccessful();
        $client->submit($crawler->selectButton('Bestätigen')->form());
        self::assertResponseRedirects('/profile/');

        self::assertSame($newEmail, $this->accounts('stravaId')[0]->getEmail());

        $crawler = $client->request('GET', '/profile/');
        self::assertResponseIsSuccessful('Nach dem Hinterlegen bleibt das Konto angemeldet.');
        self::assertCount(0, $crawler->filter('#oauth-migration-hint')->selectLink('E-Mail-Adresse hinterlegen'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function loginInputsWithoutAddress(): iterable
    {
        yield 'Ersatzkennung' => ['account-identifier'];
        // Ein leeres Feld wird zu null. Auf main fand findOneBy(['email' => null])
        // per IS NULL ein beliebiges Konto ohne Adresse und baute ihm einen Link.
        yield 'leer' => [''];
        yield 'ohne @' => ['kein-at-zeichen'];
    }

    /**
     * Die Ersatzkennung ist keine Adresse: Ueber das Anmeldeformular darf mit ihr
     * weder ein Link entstehen noch eine Mail rausgehen. Dasselbe gilt fuer ein
     * leeres Feld und jede Eingabe ohne '@' — waehrend ein Konto ohne Adresse
     * existiert, das ein IS-NULL-Treffer erwischen wuerde.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('loginInputsWithoutAddress')]
    public function testLoginFormRefusesInputWithoutAddress(string $input): void
    {
        $user = $this->createAccount('stravaId');

        if ('account-identifier' === $input) {
            $input = $user->getUserIdentifier();
        }

        $client = $this->client();
        self::getContainer()->set(CaptchaInterface::class, new class implements CaptchaInterface {
            public function checkCaptcha(Request $request): bool
            {
                return true;
            }
        });

        $form = $client->request('GET', '/login')->filter('input[name="login[email]"]')->closest('form')->form();
        $client->submit($form, ['login[email]' => $input]);

        self::assertResponseRedirects('/login');
        self::assertEmailCount(0);
        // Belegt genau diesen Zweig, nicht Captcha oder Ratenbegrenzer.
        $session = $client->getRequest()->getSession();
        self::assertInstanceOf(FlashBagAwareSessionInterface::class, $session);
        self::assertSame(['Bitte gib eine gültige E-Mail-Adresse an.'], $session->getFlashBag()->peek('error'));
    }

    public function testNoLoginLinkIsIssuedForAnAccountWithoutEmail(): void
    {
        $user = $this->createAccount('stravaId');
        $this->client();

        $this->expectException(\LogicException::class);
        self::getContainer()->get('security.authenticator.login_link_handler.main')->createLoginLink($user);
    }

    private function client(): KernelBrowser
    {
        self::ensureKernelShutdown();
        $client = self::createClient();
        $client->disableReboot();
        self::getContainer()->get('cache.rate_limiter')->clear();

        $providerId = $this->providerId;
        $facebookEmail = $this->facebookEmail;
        $facebookName = $this->facebookName ?? 'Rad Fahrerin '.$providerId;

        self::getContainer()->set('hwi_oauth.http_client', new MockHttpClient(static function (string $method, string $url) use ($providerId, $facebookEmail, $facebookName): JsonMockResponse {
            if (str_contains($url, '/oauth/token') || str_contains($url, '/oauth/access_token')) {
                return new JsonMockResponse(['access_token' => 'token', 'token_type' => 'Bearer', 'expires_in' => 3600]);
            }

            // Strava liefert nie eine Adresse, Facebook nur, wenn der Test sie setzt.
            if (str_contains($url, 'graph.facebook.com')) {
                return new JsonMockResponse(['id' => $providerId, 'name' => $facebookName] + (null !== $facebookEmail ? ['email' => $facebookEmail] : []));
            }

            return new JsonMockResponse(['id' => (int) $providerId, 'firstname' => 'Rad', 'lastname' => 'Fahrerin', 'username' => 'fahrerin-'.$providerId]);
        }));

        return $client;
    }

    private function signInVia(KernelBrowser $client, string $service, bool $remember = false): void
    {
        $client->request('GET', '/connect/'.$service);
        self::assertResponseRedirects();
        parse_str((string) parse_url((string) $client->getResponse()->headers->get('Location'), \PHP_URL_QUERY), $query);
        self::assertIsString($query['state'] ?? null);

        $parameters = ['code' => 'code', 'state' => $query['state']];

        if ($remember) {
            $parameters['_remember_me'] = '1';
        }

        $client->request('GET', '/login/check-'.$service, $parameters);

        self::assertResponseRedirects();
        self::assertStringNotContainsString('/login', (string) $client->getResponse()->headers->get('Location'), 'Anmeldung gescheitert');
    }

    private function createAccount(string $property): User
    {
        $user = (new User())->setUsername('ohne-mail-'.$this->providerId)->setEnabled(true);

        if ('stravaId' === $property) {
            $user->setStravaId($this->providerId);
        } else {
            $user->setFacebookId($this->providerId);
        }

        $this->client();
        $em = self::getContainer()->get('doctrine')->getManager();
        $em->persist($user);
        $em->flush();

        return $user;
    }

    /**
     * @return list<User>
     */
    private function accounts(string $property): array
    {
        $em = self::getContainer()->get('doctrine')->getManager();
        $em->clear();

        return $em->getRepository(User::class)->findBy([$property => $this->providerId]);
    }

    private function base64UrlDecode(string $value): string
    {
        return (string) base64_decode(strtr($value, '-_', '+/'), true);
    }
}
