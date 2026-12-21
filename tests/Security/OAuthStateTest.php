<?php declare(strict_types=1);

namespace Tests\Security;

use App\Entity\User;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Tests\Controller\AbstractControllerTestCase;

/**
 * Fund F6: Der OAuth-Rueckweg (/login/check-strava, /login/check-facebook)
 * nimmt einen Autorisierungscode nur mit dem state an, den diese Sitzung beim
 * Aufbruch zum Anbieter bekommen hat. Sonst koennte eine fremde Seite ihren
 * eigenen Code unterschieben und den Besucher in ihr Konto setzen.
 */
final class OAuthStateTest extends AbstractControllerTestCase
{
    private string $stravaId;

    /** @var list<string> */
    private array $requestedUrls = [];

    protected function setUp(): void
    {
        $this->stravaId = (string) random_int(10_000_000, 99_999_999);
    }

    protected function tearDown(): void
    {
        $em = self::getContainer()->get('doctrine')->getManager();
        $em->clear();

        foreach ($em->getRepository(User::class)->findBy(['stravaId' => $this->stravaId]) as $user) {
            $em->remove($user);
        }

        $em->flush();

        parent::tearDown();
    }

    public function testCallbackWithoutStateIsRejected(): void
    {
        $client = $this->client();

        $client->request('GET', '/login/check-strava', ['code' => 'code-des-angreifers']);

        self::assertResponseRedirects();
        self::assertFalse($this->isSignedIn($client));
        self::assertSame([], $this->requestedUrls, 'Ohne gueltigen state darf der Code nicht eingetauscht werden.');
        self::assertSame(0, $this->accounts());
    }

    public function testStateOfAnotherSessionIsRejected(): void
    {
        $attacker = $this->client();
        $state = $this->startLogin($attacker, 'strava');

        self::ensureKernelShutdown();
        $victim = $this->client();
        $victim->request('GET', '/login/check-strava', ['code' => 'code-des-angreifers', 'state' => $state]);

        self::assertResponseRedirects();
        self::assertFalse($this->isSignedIn($victim));
        self::assertSame([], $this->requestedUrls);
        self::assertSame(0, $this->accounts());
    }

    public function testOwnLoginWithStateSucceedsOnce(): void
    {
        $client = $this->client();
        $this->linkedAccount();
        $state = $this->startLogin($client, 'strava');

        $client->request('GET', '/login/check-strava', ['code' => 'eigener-code', 'state' => $state]);

        self::assertTrue($this->isSignedIn($client));
        self::assertSame(1, $this->accounts());

        self::assertSame(1, $this->tokenExchanges());

        // Der state gilt nur einmal, auch in derselben Sitzung.
        $client->request('GET', '/login/check-strava', ['code' => 'eigener-code', 'state' => $state]);
        self::assertResponseRedirects();
        self::assertSame(1, $this->tokenExchanges(), 'Ein zweites Mal wird der Code nicht eingetauscht.');
    }

    /**
     * Fund F37: Ueber Facebook/Strava entstehen keine neuen Konten mehr; die
     * Adresse des Anbieters waere sonst ungeprueft Kennung des Anmeldelinks.
     */
    public function testUnknownOAuthAccountCreatesNoAccount(): void
    {
        $client = $this->client();
        $state = $this->startLogin($client, 'strava');

        $client->request('GET', '/login/check-strava', ['code' => 'eigener-code', 'state' => $state]);
        self::assertResponseRedirects();

        $crawler = $client->followRedirect();
        self::assertStringContainsString('keine neuen Konten', $crawler->filter('body')->text());
        // Als rote Meldung: das Layout setzt den Flash-Typ „error“ auf alert-danger um.
        self::assertStringContainsString('keine neuen Konten', $crawler->filter('.alert-danger')->text());
        self::assertCount(0, $crawler->filter('.alert-error'));

        self::assertFalse($this->isSignedIn($client));
        self::assertSame(0, $this->accounts());
    }

    public function testFacebookLoginSendsState(): void
    {
        $client = $this->client();

        self::assertNotSame('', $this->startLogin($client, 'facebook'));
    }

    /**
     * Konto-Verknuepfung ueber HWIOAuth (/connect/service/…) ist nicht eingerichtet
     * und darf es ohne eigene state-Pruefung auch nicht werden.
     */
    public function testAccountConnectIsDisabled(): void
    {
        $client = $this->client();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $client->request('GET', '/connect/service/strava', ['code' => 'code-des-angreifers']);

        self::assertResponseStatusCodeSame(404);
        self::assertSame([], $this->requestedUrls);
    }

    private function client(): KernelBrowser
    {
        $client = self::createClient();
        $client->disableReboot();
        self::getContainer()->get('cache.rate_limiter')->clear();

        $this->requestedUrls = [];
        $urls = &$this->requestedUrls;
        $stravaId = $this->stravaId;

        self::getContainer()->set('hwi_oauth.http_client', new MockHttpClient(static function (string $method, string $url) use (&$urls, $stravaId): JsonMockResponse {
            $urls[] = $url;

            if (str_contains($url, '/oauth/token')) {
                return new JsonMockResponse(['access_token' => 'token', 'token_type' => 'Bearer', 'expires_in' => 3600]);
            }

            // Mit Adresse: Konten ohne kommen derzeit gar nicht hinein („Empty user identifier“).
            return new JsonMockResponse(['id' => (int) $stravaId, 'firstname' => 'Ana', 'lastname' => 'Greifer', 'username' => 'greifer-'.$stravaId, 'email' => 'strava-'.$stravaId.'@example.org']);
        }));

        return $client;
    }

    /**
     * Startet die Anmeldung wie der Knopf auf /login und gibt den state zurueck,
     * den die Seite dem Anbieter mitgibt.
     */
    private function startLogin(KernelBrowser $client, string $service): string
    {
        $client->request('GET', '/connect/'.$service);

        self::assertResponseRedirects();
        parse_str((string) parse_url((string) $client->getResponse()->headers->get('Location'), \PHP_URL_QUERY), $query);
        self::assertIsString($query['state'] ?? null, 'Der Anbieter muss einen state bekommen.');

        return $query['state'];
    }

    /**
     * Ein bestehendes, mit Strava verknuepftes Konto (neue entstehen nicht mehr).
     */
    private function linkedAccount(): void
    {
        $em = self::getContainer()->get('doctrine')->getManager();

        $user = new User();
        $user->setUsername('greifer-'.$this->stravaId);
        $user->setEmail('strava-'.$this->stravaId.'@example.org');
        $user->setStravaId($this->stravaId);
        $user->setEnabled(true);
        $em->persist($user);
        $em->flush();
    }

    private function tokenExchanges(): int
    {
        return count(array_filter($this->requestedUrls, static fn (string $url): bool => str_contains($url, '/oauth/token')));
    }

    private function isSignedIn(KernelBrowser $client): bool
    {
        $client->request('GET', '/profile/');

        return $client->getResponse()->isSuccessful();
    }

    private function accounts(): int
    {
        $em = self::getContainer()->get('doctrine')->getManager();
        $em->clear();

        return count($em->getRepository(User::class)->findBy(['stravaId' => $this->stravaId]));
    }
}
