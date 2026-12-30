<?php declare(strict_types=1);

namespace Tests\Security;

use App\Entity\User;
use App\Entity\WebauthnCredential;
use App\Repository\WebauthnCredentialRepository;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Uid\Uuid;
use Tests\Controller\AbstractControllerTestCase;
use Webauthn\CredentialRecord;
use Webauthn\TrustPath\EmptyTrustPath;

/**
 * Fund F23: Remember-me-Cookies und Sitzungen anderer Geraete enden, wenn ein
 * Passkey geloescht, eine OAuth-Verbindung getrennt oder „Auf allen anderen
 * Geraeten abmelden“ gewaehlt wird. Kontoaenderungen, die einen dauerhaften
 * Zugang schaffen, verlangen eine frische Anmeldung.
 */
final class SessionRevocationTest extends AbstractControllerTestCase
{
    private const string EMAIL = 'cyclist@criticalmass.in';
    private const string NEW_EMAIL = 'cyclist-neu@criticalmass.in';

    private KernelBrowser $client;


    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        self::getContainer()->get('cache.rate_limiter')->clear();
        // Verbrauchte Links: Ein Link derselben Sekunde aus einem frueheren Test waere schon verbraucht.
        self::getContainer()->get('cache.login_link')->clear();
        // Beendete Cookies ebenso: Zwei derselben Sekunde sind gleich, das neue waere sofort beendet.
        self::getContainer()->get('cache.remember_me')->clear();
    }

    protected function tearDown(): void
    {
        $em = self::getContainer()->get('doctrine')->getManager();
        $em->clear();
        $user = $em->getRepository(User::class)->findOneBy(['email' => self::EMAIL])
            ?? $em->getRepository(User::class)->findOneBy(['email' => self::NEW_EMAIL]);
        $user->setEmail(self::EMAIL)->setStravaId(null);

        foreach ($em->getRepository(WebauthnCredential::class)->findBy(['userHandle' => $user->getWebauthnUserHandle()]) as $credential) {
            $em->remove($credential);
        }

        $em->flush();

        parent::tearDown();
    }

    public function testSignOutOtherDevicesEndsTheirCookiesAndSessionsButKeepsThisDevice(): void
    {
        $otherCookie = $this->rememberMeCookie();
        $otherSession = $this->sessionCookie();
        $ownCookie = $this->rememberMeCookie();

        self::assertTrue($this->signedInWith($otherCookie), 'Vorher gilt das Cookie des anderen Geraets.');
        self::assertTrue($this->signedInWith($otherSession));

        // Dieses Geraet: angemeldet ueber sein Remember-me-Cookie, dann frisch angemeldet.
        $this->useOnly($ownCookie);
        $crawler = $this->client->request('GET', '/profile/');
        self::assertCount(0, $crawler->selectButton('Auf allen anderen Geräten abmelden'));
        self::assertSame('/profile/reauthenticate/profile', $crawler->selectLink('Auf allen anderen Geräten abmelden')->attr('href'));
        $this->consumeLoginLink($this->client, $this->link(true));
        $crawler = $this->client->request('GET', '/profile/');
        $this->client->submit($crawler->selectButton('Auf allen anderen Geräten abmelden')->form());
        self::assertResponseRedirects('/profile/');

        self::assertFalse($this->signedInWith($otherCookie), 'Das Cookie des anderen Geraets gilt nicht mehr.');
        self::assertFalse($this->signedInWith($otherSession), 'Die Sitzung des anderen Geraets endet.');

        // Dieses Geraet hat ein neues Cookie bekommen und bleibt angemeldet, auch ohne Sitzung.
        $renewed = $this->client->getCookieJar()->get('REMEMBERME');
        self::assertNotNull($renewed);
        self::assertTrue($this->signedInWith($renewed));
    }

    public function testDeletingAPasskeyEndsOtherDevices(): void
    {
        $otherCookie = $this->rememberMeCookie();
        $credential = $this->createPasskey();

        $this->consumeLoginLink($this->client, $this->link());
        $crawler = $this->client->request('GET', '/profile/passkeys');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter(sprintf('form[action$="/profile/passkeys/%d/delete"]', $credential))->form());
        self::assertResponseRedirects();
        $this->client->request('GET', '/profile/');
        self::assertResponseIsSuccessful('Wer loescht, bleibt angemeldet.');

        self::assertFalse($this->signedInWith($otherCookie));
    }

    /**
     * Bestaetigt wird auf einem Geraet, das nur ueber Remember-me angemeldet ist
     * (die Mail kommt oft spaeter). Danach gelten fremde Cookies und Sitzungen nicht
     * mehr, das eigene Geraet bekommt ein neues Cookie.
     */
    public function testConfirmingAnEmailChangeEndsOtherDevicesAndWorksWithRememberMe(): void
    {
        $otherCookie = $this->rememberMeCookie();
        $otherSession = $this->sessionCookie();
        $ownCookie = $this->rememberMeCookie();

        // Beantragt mit frischer Anmeldung.
        $this->consumeLoginLink($this->client, $this->link());
        $crawler = $this->client->request('GET', '/profile/email');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->selectButton('Speichern')->form(['user_email[email]' => self::NEW_EMAIL]));
        self::assertResponseRedirects('/profile/');
        $message = self::getMailerMessage();
        self::assertInstanceOf(\Symfony\Component\Mime\Email::class, $message);
        self::assertSame(1, preg_match('#https?://[^/"]+(/profile/email/confirm/[0-9a-f]{64})#', (string) $message->getHtmlBody(), $match));

        // Bestaetigt auf dem Geraet, das nur sein Remember-me-Cookie hat.
        $this->useOnly($ownCookie);
        $crawler = $this->client->request('GET', $match[1]);
        self::assertResponseIsSuccessful('Bestaetigen geht auch mit Remember-me.');
        $this->client->submit($crawler->selectButton('Bestätigen')->form());
        self::assertResponseRedirects('/profile/');

        self::assertFalse($this->signedInWith($otherCookie));
        self::assertFalse($this->signedInWith($otherSession));

        $renewed = $this->client->getCookieJar()->get('REMEMBERME');
        self::assertNotNull($renewed);
        self::assertNotSame($ownCookie->getValue(), $renewed->getValue());
        self::assertTrue($this->signedInWith($renewed), 'Das eigene Geraet bleibt angemeldet.');
    }

    public function testDisconnectingStravaEndsOtherDevices(): void
    {
        $em = self::getContainer()->get('doctrine')->getManager();
        $em->getRepository(User::class)->findOneBy(['email' => self::EMAIL])->setStravaId('4711');
        $em->flush();
        $em->clear();

        $otherCookie = $this->rememberMeCookie();
        $otherSession = $this->sessionCookie();

        $this->consumeLoginLink($this->client, $this->link(true));
        $crawler = $this->client->request('GET', '/profile/');
        $this->client->submit($crawler->selectButton('Verbindung zu Strava trennen')->form());
        self::assertResponseRedirects('/profile/');

        $em->clear();
        self::assertNull($em->getRepository(User::class)->findOneBy(['email' => self::EMAIL])->getStravaId());
        self::assertFalse($this->signedInWith($otherCookie));
        self::assertFalse($this->signedInWith($otherSession));
        $this->client->request('GET', '/profile/');
        self::assertResponseIsSuccessful('Wer trennt, bleibt angemeldet.');
    }

    /**
     * Ansehen und Widerrufen bleiben mit Remember-me moeglich. Anlegen und Loeschen
     * fuehren ueber /login und zurueck.
     */
    public function testRememberedDeviceSeesListsButCreatesOnlyAfterAFreshLogin(): void
    {
        $this->createPasskey();
        $cookie = $this->rememberMeCookie();
        $this->useOnly($cookie);

        $crawler = $this->client->request('GET', '/profile/passkeys');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-action="passkey#register"]');
        self::assertCount(0, $crawler->filter('form[action*="/delete"]'));
        self::assertCount(2, $crawler->filter('a[href="/profile/reauthenticate/passkeys"]'));

        $this->client->request('GET', '/profile/api-tokens');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('form[name="api_token"]');
        self::assertSelectorExists('a[href="/profile/reauthenticate/api-tokens"]');

        // Der Weg zur frischen Anmeldung endet wieder auf der Passkey-Seite.
        $this->client->request('GET', '/profile/reauthenticate/passkeys');
        self::assertResponseRedirects('/login');
        $this->consumeLoginLink($this->client, $this->link());
        self::assertResponseRedirects('/profile/reauthenticate/passkeys');
        $this->client->followRedirect();
        self::assertResponseRedirects('/profile/passkeys');
        $this->client->followRedirect();
        self::assertSelectorExists('[data-action="passkey#register"]');
        self::assertSelectorExists('form[action*="/delete"]');

        $this->client->request('GET', '/profile/api-tokens');
        self::assertSelectorExists('form[name="api_token"]');
    }

    public function testReauthenticateOnlyLeadsToKnownPages(): void
    {
        $this->consumeLoginLink($this->client, $this->link());

        $this->client->request('GET', '/profile/reauthenticate/profile');
        self::assertResponseRedirects('/profile/');

        // Nur feste Ziele: Alles andere endet (nach der Schraegstrich-Umleitung) im 404.
        $this->client->followRedirects();
        $this->client->request('GET', '/profile/reauthenticate/https:%2F%2Fexample.org');
        self::assertResponseStatusCodeSame(404);
        self::assertSame('localhost', $this->client->getRequest()->getHost());
    }

    public function testOldCookiesStayValidUntilTheStampIsRenewedForTheFirstTime(): void
    {
        // Wie Doctrine ein bestehendes Konto laedt: ohne Konstruktor.
        $user = (new \ReflectionClass(User::class))->newInstanceWithoutConstructor()->setEmail('stempel@example.org');

        // Wie die Signatur bisher (signature_properties: [email]) — alte Cookies und Sitzungen bleiben gueltig.
        self::assertSame('stempel@example.org', $user->getRememberMeFingerprint());
        self::assertSame('', $user->getPassword());

        $user->renewSecurityStamp();

        self::assertNotSame('stempel@example.org', $user->getRememberMeFingerprint());
        self::assertSame($user->getSecurityStamp(), $user->getPassword());
        self::assertSame(64, strlen((string) $user->getSecurityStamp()));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function sensitivePages(): iterable
    {
        yield 'Mailadresse aendern' => ['GET', '/profile/email'];
        yield 'Passkey anlegen' => ['POST', '/passkey/register/options'];
        yield 'API-Token anlegen' => ['POST', '/profile/api-tokens'];
        yield 'OAuth trennen' => ['POST', '/profile/connection/strava/disconnect'];
        yield 'Datenexport' => ['GET', '/profile/export'];
        yield 'Konto loeschen' => ['GET', '/profile/delete'];
        yield 'Benutzername' => ['GET', '/profile/username'];
        yield 'Andere Geraete abmelden' => ['POST', '/profile/sign-out-other-devices'];
        yield 'Weg zur frischen Anmeldung' => ['GET', '/profile/reauthenticate/passkeys'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('sensitivePages')]
    public function testSensitiveChangesNeedAFreshLogin(string $method, string $path): void
    {
        $cookie = $this->rememberMeCookie();

        $this->useOnly($cookie);
        $this->client->request('GET', '/profile/');
        self::assertResponseIsSuccessful('Das Cookie allein meldet an.');

        $this->client->request($method, $path, [], [], ['CONTENT_TYPE' => 'application/json'], '{}');
        self::assertResponseRedirects('/login');
    }

    public function testSensitivePagesOpenAfterAFreshLogin(): void
    {
        $this->consumeLoginLink($this->client, $this->link());

        foreach (['/profile/email', '/profile/passkeys', '/profile/api-tokens'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseIsSuccessful($path);
        }
    }

    public function testDeletingAPasskeyNeedsAFreshLogin(): void
    {
        $credential = $this->createPasskey();
        $this->useOnly($this->rememberMeCookie());

        $this->client->request('POST', sprintf('/profile/passkeys/%d/delete', $credential));

        self::assertResponseRedirects('/login');
        self::assertNotNull(self::getContainer()->get('doctrine')->getRepository(WebauthnCredential::class)->find($credential));
    }

    /**
     * Abmelden beendet alle Cookies dieser Anmeldung, auch das von vor der letzten
     * Erneuerung. Das andere Geraet bleibt angemeldet.
     */
    public function testSigningOutEndsTheCookiesOfThisLoginOnly(): void
    {
        $otherCookie = $this->rememberMeCookie();
        // Das Cookie haengt an der Sekunde der Ausstellung.
        sleep(1);
        $firstCookie = $this->rememberMeCookie();
        sleep(1);

        $this->useOnly($firstCookie);
        $crawler = $this->client->request('GET', '/profile/');
        $renewedCookie = $this->client->getCookieJar()->get('REMEMBERME');
        self::assertNotSame($firstCookie->getValue(), $renewedCookie->getValue());

        $this->client->submit($crawler->selectButton('Abmelden')->form(), [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseRedirects();
        self::assertNull($this->client->getCookieJar()->get('REMEMBERME'));

        self::assertFalse($this->signedInWith($renewedCookie));
        self::assertFalse($this->signedInWith($firstCookie));
        self::assertTrue($this->signedInWith($otherCookie));
    }

    public function testSignOutOtherDevicesEndsOpenLoginLinks(): void
    {
        $openLink = $this->link();
        $this->consumeLoginLink($this->client, $this->link());
        $crawler = $this->client->request('GET', '/profile/');
        $this->client->submit($crawler->selectButton('Auf allen anderen Geräten abmelden')->form());
        self::assertResponseRedirects('/profile/');

        $this->client->getCookieJar()->clear();
        $this->consumeLoginLink($this->client, $openLink);
        $this->client->request('GET', '/profile/');
        self::assertFalse($this->client->getResponse()->isSuccessful());

        // Ein neuer Link gilt.
        $this->client->getCookieJar()->clear();
        $this->consumeLoginLink($this->client, $this->link());
        $this->client->request('GET', '/profile/');
        self::assertResponseIsSuccessful();
    }

    /**
     * Zwei Browser mit demselben Cookie: Meldet sich einer ab, endet auch die Sitzung,
     * die im anderen aus diesem Cookie entstanden ist.
     */
    public function testSigningOutEndsSessionsOpenedWithTheCookiesOfThisLogin(): void
    {
        $otherLogin = $this->rememberMeCookie();
        // Das Cookie haengt an der Sekunde der Ausstellung.
        sleep(1);
        $cookie = $this->rememberMeCookie();
        sleep(1);

        $unrelatedSession = $this->sessionOf($otherLogin);
        $session = $this->sessionOf($cookie);
        self::assertTrue($this->signedInWith($session));

        $this->useOnly($cookie);
        $crawler = $this->client->request('GET', '/profile/');
        $this->client->submit($crawler->selectButton('Abmelden')->form(), [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);

        self::assertFalse($this->signedInWith($session));
        self::assertTrue($this->signedInWith($unrelatedSession));
    }

    /** Die Sitzung, die der Aufruf mit nur diesem Remember-me-Cookie eroeffnet. */
    private function sessionOf(Cookie $rememberMe): Cookie
    {
        $this->useOnly($rememberMe);
        $this->client->request('GET', '/profile/');
        self::assertResponseIsSuccessful();
        $session = $this->client->getCookieJar()->get('MOCKSESSID');
        self::assertNotNull($session);
        $this->client->getCookieJar()->clear();

        return $session;
    }

    /**
     * Wer sich im selben Browser neu anmeldet, ersetzt die vorige Anmeldung. Deren
     * Cookies enden mit, auch wenn die neue nicht „Angemeldet bleiben“ verlangt.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('rememberChoices')]
    public function testANewLoginInTheSameBrowserEndsThePreviousCookies(bool $remember): void
    {
        $otherCookie = $this->rememberMeCookie();
        // Das Cookie haengt an der Sekunde der Ausstellung.
        sleep(1);
        $firstCookie = $this->rememberMeCookie();
        sleep(1);

        $this->useOnly($firstCookie);
        $this->client->request('GET', '/profile/');
        $renewedCookie = $this->client->getCookieJar()->get('REMEMBERME');
        self::assertNotSame($firstCookie->getValue(), $renewedCookie->getValue());
        self::assertTrue($this->signedInWith($renewedCookie), 'Die Erneuerung selbst beendet nichts.');
        sleep(1);

        $this->client->request('GET', '/profile/reauthenticate/profile');
        $this->consumeLoginLink($this->client, $this->link($remember));

        $newCookie = $this->client->getCookieJar()->get('REMEMBERME');
        self::assertSame($remember, null !== $newCookie);
        self::assertFalse($this->signedInWith($firstCookie));
        self::assertFalse($this->signedInWith($renewedCookie));
        self::assertTrue($this->signedInWith($otherCookie));

        if (null !== $newCookie) {
            self::assertTrue($this->signedInWith($newCookie));
        }

        $crawler = $this->client->request('GET', '/profile/');
        $this->client->submit($crawler->selectButton('Abmelden')->form(), [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);

        self::assertFalse($this->signedInWith($firstCookie));

        if (null !== $newCookie) {
            self::assertFalse($this->signedInWith($newCookie));
        }
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function rememberChoices(): iterable
    {
        yield 'mit Angemeldet bleiben' => [true];
        yield 'ohne Angemeldet bleiben' => [false];
    }

    private function link(bool $remember = false): string
    {
        $user = self::getContainer()->get('doctrine')->getRepository(User::class)->findOneBy(['email' => self::EMAIL]);
        $url = self::getContainer()->get('security.authenticator.login_link_handler.main')->createLoginLink($user, null, null, ['nonce' => bin2hex(random_bytes(8))])->getUrl();

        return $remember ? $url.'&_remember_me=1' : $url;
    }

    /**
     * Meldet ein neues „Geraet“ mit „Angemeldet bleiben“ an und gibt dessen Cookie zurueck.
     */
    private function rememberMeCookie(): Cookie
    {
        $this->client->getCookieJar()->clear();
        $this->consumeLoginLink($this->client, $this->link(true));
        $cookie = $this->client->getCookieJar()->get('REMEMBERME');
        self::assertNotNull($cookie);
        $this->client->getCookieJar()->clear();

        return $cookie;
    }

    /**
     * Meldet ein neues „Geraet“ ohne „Angemeldet bleiben“ an und gibt dessen Sitzungscookie zurueck.
     */
    private function sessionCookie(): Cookie
    {
        $this->client->getCookieJar()->clear();
        $this->consumeLoginLink($this->client, $this->link());
        $cookie = $this->client->getCookieJar()->get('MOCKSESSID');
        self::assertNotNull($cookie);
        $this->client->getCookieJar()->clear();

        return $cookie;
    }

    private function useOnly(Cookie $cookie): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->getCookieJar()->set($cookie);
    }

    private function signedInWith(Cookie $cookie): bool
    {
        $jar = $this->client->getCookieJar();
        $saved = $jar->all();

        $this->useOnly($cookie);
        $this->client->request('GET', '/profile/');
        $signedIn = $this->client->getResponse()->isSuccessful();

        $jar->clear();

        foreach ($saved as $kept) {
            $jar->set($kept);
        }

        return $signedIn;
    }

    private function createPasskey(): int
    {
        $em = self::getContainer()->get('doctrine')->getManager();
        $user = $em->getRepository(User::class)->findOneBy(['email' => self::EMAIL]);
        $handle = $user->getWebauthnUserHandle() ?? (string) Uuid::v4();
        $user->setWebauthnUserHandle($handle);
        $em->flush();

        $rawId = random_bytes(32);

        /** @var WebauthnCredentialRepository $repository */
        $repository = $em->getRepository(WebauthnCredential::class);
        $repository->saveCredentialRecord(CredentialRecord::create(
            $rawId,
            'public-key',
            ['internal'],
            'none',
            EmptyTrustPath::create(),
            Uuid::fromString('00000000-0000-0000-0000-000000000000'),
            random_bytes(77),
            $handle,
            0,
        ));
        $em->clear();

        $credential = $repository->findOneByCredentialId($rawId);
        self::assertInstanceOf(WebauthnCredential::class, $credential);

        return (int) $credential->getId();
    }
}
