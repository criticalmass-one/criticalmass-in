<?php declare(strict_types=1);

namespace Tests\Security;

use App\Entity\User;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Tests\Controller\AbstractControllerTestCase;

/**
 * Fund F22: Der Anmeldelink meldet erst nach einer Bestaetigung per POST (mit
 * CSRF-Token) an und gilt genau einmal.
 */
final class LoginLinkConfirmationTest extends AbstractControllerTestCase
{
    private const string EMAIL = 'testuser@criticalmass.in';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        // Die Login-Drosselung ueberdauert sonst den Testlauf.
        self::getContainer()->get('cache.rate_limiter')->clear();
        // Verbrauchte Links: Ein Link derselben Sekunde aus einem frueheren Test waere schon verbraucht.
        self::getContainer()->get('cache.login_link')->clear();
    }

    public function testOpeningTheLinkOnlyShowsAConfirmationPage(): void
    {
        $link = $this->link();

        $crawler = $this->client->request('GET', $link);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString(self::EMAIL, $crawler->filter('.login-card')->text());
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertStringContainsString("form-action 'self';", (string) $this->client->getResponse()->headers->get('Content-Security-Policy-Report-Only'));
        self::assertFalse($this->isSignedIn(), 'Ein GET (etwa durch einen Linkpruefer) darf nicht anmelden.');

        // Der Linkpruefer hat ihn nicht verbraucht.
        $this->consumeLoginLink($this->client, $link);
        self::assertTrue($this->isSignedIn());
    }

    public function testTheLinkWorksOnlyOnce(): void
    {
        $link = $this->link();

        $this->consumeLoginLink($this->client, $link);
        self::assertTrue($this->isSignedIn());

        // Ein zweiter Browser, etwa mit dem Link aus Verlauf oder Log.
        $this->client->getCookieJar()->clear();
        $this->consumeLoginLink($this->client, $link);

        self::assertFalse($this->isSignedIn());
    }

    public function testAForeignPageCannotSubmitTheLinkWithoutToken(): void
    {
        $link = $this->link();
        parse_str((string) parse_url($link, \PHP_URL_QUERY), $fields);

        // So saehe ein selbst abschickendes Formular auf einer fremden Seite aus.
        $this->client->request('POST', '/login_check', $fields);
        self::assertResponseRedirects();
        self::assertFalse($this->isSignedIn());

        $this->client->request('POST', '/login_check', $fields + ['_csrf_token' => 'geraten']);
        self::assertFalse($this->isSignedIn());

        // Die abgelehnten Versuche haben den Link nicht verbraucht.
        $this->consumeLoginLink($this->client, $link);
        self::assertTrue($this->isSignedIn());
    }

    public function testRememberMeSurvivesTheConfirmation(): void
    {
        $this->consumeLoginLink($this->client, $this->link().'&_remember_me=1');

        self::assertNotNull($this->client->getCookieJar()->get('REMEMBERME'));
    }

    public function testWithoutRememberMeNoCookieIsSet(): void
    {
        $this->consumeLoginLink($this->client, $this->link());

        self::assertNull($this->client->getCookieJar()->get('REMEMBERME'));
    }

    public function testCheckRouteWithoutLinkGoesToTheLoginPage(): void
    {
        $this->client->request('GET', '/login_check');

        self::assertResponseRedirects('/login');
    }

    private function link(): string
    {
        $user = self::getContainer()->get('doctrine')->getRepository(User::class)->findOneBy(['email' => self::EMAIL]);

        return self::getContainer()->get('security.authenticator.login_link_handler.main')->createLoginLink($user, null, null, ['nonce' => bin2hex(random_bytes(8))])->getUrl();
    }

    private function isSignedIn(): bool
    {
        $this->client->request('GET', '/profile/');

        return $this->client->getResponse()->isSuccessful();
    }
}
