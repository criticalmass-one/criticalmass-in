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

    private KernelBrowser $client;


    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        self::getContainer()->get('cache.rate_limiter')->clear();
        // Verbrauchte Links: Ein Link derselben Sekunde aus einem frueheren Test waere schon verbraucht.
        self::getContainer()->get('cache.login_link')->clear();
    }

    protected function tearDown(): void
    {
        $em = self::getContainer()->get('doctrine')->getManager();
        $em->clear();
        $user = $em->getRepository(User::class)->findOneBy(['email' => self::EMAIL]);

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

        // Dieses Geraet: angemeldet ueber sein Remember-me-Cookie.
        $this->useOnly($ownCookie);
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

    public function testOldCookiesStayValidUntilTheStampIsRenewedForTheFirstTime(): void
    {
        $user = User::forEmail('stempel@example.org');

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
        yield 'Passkeys' => ['GET', '/profile/passkeys'];
        yield 'Passkey anlegen' => ['POST', '/passkey/register/options'];
        yield 'API-Tokens' => ['GET', '/profile/api-tokens'];
        yield 'OAuth trennen' => ['POST', '/profile/connection/strava/disconnect'];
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
