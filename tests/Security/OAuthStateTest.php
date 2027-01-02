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
    private const array STRAVA_REFUSAL = ['message' => 'Forbidden', 'errors' => [['resource' => 'Application', 'field' => 'Status', 'code' => 'Inactive']]];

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
     * Fund F37, Entscheidung vom 21.12.2026: Ueber Strava entsteht wieder ein
     * neues Konto. Strava gilt nicht als Quelle bestaetigter Adressen; das Konto
     * entsteht ohne Adresse, auch wenn die Antwort eine enthaelt.
     */
    public function testUnknownOAuthAccountCreatesAnAccountWithoutAddress(): void
    {
        $client = $this->client();
        $state = $this->startLogin($client, 'strava');

        $client->request('GET', '/login/check-strava', ['code' => 'eigener-code', 'state' => $state]);
        self::assertResponseRedirects();
        self::assertStringNotContainsString('/login', (string) $client->getResponse()->headers->get('Location'));

        self::assertTrue($this->isSignedIn($client));
        self::assertSame(1, $this->accounts());

        $em = self::getContainer()->get('doctrine')->getManager();
        $user = $em->getRepository(User::class)->findOneBy(['stravaId' => $this->stravaId]);
        self::assertInstanceOf(User::class, $user);
        self::assertNull($user->getEmail());
        self::assertNull($em->getRepository(User::class)->findOneBy(['email' => 'strava-'.$this->stravaId.'@example.org']));
    }

    /**
     * Strava schickt den Athleten schon mit dem Token. Die Anmeldung haengt damit nicht an
     * der Daten-API, die Strava einer Anwendung sperren kann.
     */
    public function testStravaLoginUsesTheAthleteFromTheTokenResponse(): void
    {
        $client = $this->client([
            '/oauth/token' => ['access_token' => 'token', 'token_type' => 'Bearer', 'expires_in' => 3600, 'athlete' => ['id' => (int) $this->stravaId, 'firstname' => 'Ana']],
            '/api/v3/athlete' => self::STRAVA_REFUSAL,
        ]);
        $state = $this->startLogin($client, 'strava');

        $client->request('GET', '/login/check-strava', ['code' => 'eigener-code', 'state' => $state]);

        self::assertTrue($this->isSignedIn($client));
        self::assertSame(1, $this->accounts());
        self::assertCount(1, $this->requestedUrls, 'Nur der Tausch des Codes, keine Abfrage der Daten-API.');
    }

    public function testARefusedProfileIsAFailedLoginAndNoServerError(): void
    {
        $client = $this->client(['/api/v3/athlete' => self::STRAVA_REFUSAL]);
        $state = $this->startLogin($client, 'strava');

        $client->request('GET', '/login/check-strava', ['code' => 'eigener-code', 'state' => $state]);

        self::assertResponseRedirects();
        self::assertStringEndsWith('/login', (string) $client->getResponse()->headers->get('Location'));
        self::assertFalse($this->isSignedIn($client));
        self::assertSame(0, $this->accounts());
    }

    /**
     * Strava stellt die Basis seiner API zum 01.06.2027 um; dafuer genuegt eine Variable.
     */
    public function testTheApiBaseUrlComesFromTheEnvironment(): void
    {
        $base = $_ENV['STRAVA_API_BASE_URL'] ?? null;
        $_ENV['STRAVA_API_BASE_URL'] = 'https://www.api-v3.strava.com';

        try {
            $client = $this->client();
            $state = $this->startLogin($client, 'strava');

            $client->request('GET', '/login/check-strava', ['code' => 'eigener-code', 'state' => $state]);

            self::assertTrue($this->isSignedIn($client));
            self::assertSame('https://www.api-v3.strava.com/athlete', $this->profileUrl());
        } finally {
            if (null === $base) {
                unset($_ENV['STRAVA_API_BASE_URL']);
            } else {
                $_ENV['STRAVA_API_BASE_URL'] = $base;
            }
        }
    }

    public function testTheApiBaseUrlDefaultsToTheCurrentOne(): void
    {
        $client = $this->client();
        $state = $this->startLogin($client, 'strava');

        $client->request('GET', '/login/check-strava', ['code' => 'eigener-code', 'state' => $state]);

        self::assertSame('https://www.strava.com/api/v3/athlete', $this->profileUrl());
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

    /**
     * @param array<string, array<string, mixed>> $answers abweichende Antworten je Teil der Adresse
     */
    private function client(array $answers = []): KernelBrowser
    {
        $client = self::createClient();
        $client->disableReboot();
        self::getContainer()->get('cache.rate_limiter')->clear();

        $this->requestedUrls = [];
        $urls = &$this->requestedUrls;
        $stravaId = $this->stravaId;

        self::getContainer()->set('hwi_oauth.http_client', new MockHttpClient(static function (string $method, string $url) use (&$urls, $stravaId, $answers): JsonMockResponse {
            $urls[] = $url;

            foreach ($answers as $part => $answer) {
                if (str_contains($url, $part)) {
                    return new JsonMockResponse($answer);
                }
            }

            if (str_contains($url, '/oauth/token')) {
                return new JsonMockResponse(['access_token' => 'token', 'token_type' => 'Bearer', 'expires_in' => 3600]);
            }

            // Strava liefert in Wirklichkeit keine Adresse; die hier darf nicht uebernommen werden.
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

    private function tokenExchanges(): int
    {
        return count(array_filter($this->requestedUrls, static fn (string $url): bool => str_contains($url, '/oauth/token')));
    }

    private function profileUrl(): ?string
    {
        foreach ($this->requestedUrls as $url) {
            if (str_contains($url, '/athlete')) {
                return strtok($url, '?') ?: null;
            }
        }

        return null;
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
