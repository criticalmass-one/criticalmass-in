<?php declare(strict_types=1);

namespace Tests\Controller\V2;

use App\Design\DesignChoice;
use Symfony\Component\BrowserKit\Cookie;
use Tests\OAuth2\AbstractOAuth2FlowTestCase;

/**
 * Der echte Ablauf statt einer Vorlage mit Hand-Variablen (Prüfbericht S41).
 */
final class OAuth2ConsentTest extends AbstractOAuth2FlowTestCase
{
    protected function setUp(): void
    {
        $_ENV['FEATURE_DESIGN_V2'] = 'true';

        parent::setUp();

        $this->client->getCookieJar()->set(new Cookie(DesignChoice::COOKIE, DesignChoice::V2));
    }

    protected function tearDown(): void
    {
        unset($_ENV['FEATURE_DESIGN_V2']);

        parent::tearDown();
    }

    public function testApprovingLeadsToAToken(): void
    {
        $this->client->loginUser($this->createUser(), 'user');
        $clientId = $this->registerClient(['ride:read'], 'Claude');

        $crawler = $this->client->request('GET', $this->authorizeUrl($clientId));

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('body.cm-v2');
        self::assertSelectorTextContains('.cm-consent', 'Claude');
        self::assertSelectorTextContains('#oauth2-redirect-host', 'connector.example.org');
        self::assertSelectorTextContains('#oauth2-read-scopes', 'lesen');
        self::assertSelectorNotExists('input[name="authorize_url"]');
        self::assertCount(1, $crawler->filter('form[action="/oauth2/consent"] input[name="_token"]'));

        $token = $this->exchangeCode($clientId, $this->obtainCode($clientId));

        self::assertSame(200, $this->health($token['access_token']));
    }

    public function testDenyingReturnsToTheAppWithoutACode(): void
    {
        $this->client->loginUser($this->createUser(), 'user');

        $crawler = $this->client->request('GET', $this->authorizeUrl($this->registerClient()));
        $this->submitConsent($crawler, 'Ablehnen');
        $this->client->followRedirect();

        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertStringStartsWith(self::REDIRECT_URI, $location);
        self::assertStringContainsString('error=access_denied', $location);
    }

    public function testWriteScopesAreOnlyGrantedWhenTicked(): void
    {
        $this->client->loginUser($this->createUser(['ROLE_ADMIN']), 'user');
        $clientId = $this->registerClient(['ride:read', 'ride:write']);

        $crawler = $this->client->request('GET', $this->authorizeUrl($clientId, 'ride:read ride:write'));
        self::assertSelectorTextContains('#oauth2-write-scopes legend', 'connector.example.org');
        self::assertCount(1, $crawler->filter('#oauth2-write-scopes input[name="write_scopes[]"][value="ride:write"]'));
        self::assertCount(0, $crawler->filter('#oauth2-write-scopes input[checked]'));

        $token = $this->exchangeCode($clientId, $this->obtainCode($clientId, 'ride:read ride:write'));
        self::assertNotContains('ride:write', self::scopesOf($token['access_token']));

        $token = $this->exchangeCode($clientId, $this->obtainCode($clientId, 'ride:read ride:write', true));
        self::assertContains('ride:write', self::scopesOf($token['access_token']));
    }

    public function testAUsedRequestShowsTheErrorPage(): void
    {
        $this->client->loginUser($this->createUser(), 'user');

        $crawler = $this->client->request('GET', $this->authorizeUrl($this->registerClient()));
        $this->submitConsent($crawler, 'Ablehnen');
        $this->submitConsent($crawler, 'Erlauben');

        self::assertResponseStatusCodeSame(400);
        self::assertSelectorExists('body.cm-v2');
        self::assertSelectorTextContains('#oauth2-error', 'abgelaufen');
    }

    public function testAConnectedAppIsListedAndCanBeRevoked(): void
    {
        $this->client->loginUser($this->createUser(), 'user');
        $clientId = $this->registerClient(['ride:read'], 'Claude');
        $token = $this->exchangeCode($clientId, $this->obtainCode($clientId));

        $entry = $this->client->request('GET', '/profile/connected-apps')->filter('#connected-app-' . $clientId);
        self::assertSelectorExists('body.cm-v2');
        self::assertStringContainsString('connector.example.org', $entry->text());

        $this->client->submit($entry->selectButton('Widerrufen')->form());

        self::assertResponseRedirects('/profile/connected-apps');
        self::assertSame(401, $this->health($token['access_token']));
    }
}
