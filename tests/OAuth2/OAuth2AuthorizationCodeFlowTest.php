<?php declare(strict_types=1);

namespace Tests\OAuth2;

use App\OAuth2\OAuthScope;

/**
 * Spielt den vollständigen Authorization-Code-+PKCE-Flow durch, wie ihn ein
 * MCP-Connector (ChatGPT/Claude) als public Client nutzt:
 *
 *   eingeloggter User → GET /authorize → Consent-Seite → POST /oauth2/consent
 *   → Redirect zurück auf /authorize → Authorization Code → POST /token
 *   → Access Token → GET /mcp/health.
 *
 * Dazu die Absicherungen aus den Funden F4 (CSRF, Bindung der Zustimmung an
 * die Anfrage, keine frei wählbare Weiterleitung), F5 (Ziel-Host, Schreibrechte
 * nur ausdrücklich) und F30 (/mcp/health ohne Kontodaten).
 */
final class OAuth2AuthorizationCodeFlowTest extends AbstractOAuth2FlowTestCase
{
    public function testFullAuthorizationCodeFlowGrantsAccessToMcp(): void
    {
        $user = $this->createUser();
        $this->client->loginUser($user, 'user');
        $clientId = $this->registerClient();

        $code = $this->obtainCode($clientId);
        $token = $this->exchangeCode($clientId, $code);
        self::assertArrayHasKey('access_token', $token);
        self::assertArrayHasKey('refresh_token', $token);

        self::assertSame(200, $this->health($token['access_token']));
    }

    public function testHealthEndpointRevealsNoAccountData(): void
    {
        $user = $this->createUser(['ROLE_ADMIN']);
        $this->client->loginUser($user, 'user');
        $clientId = $this->registerClient();

        $token = $this->exchangeCode($clientId, $this->obtainCode($clientId));

        self::assertSame(200, $this->health($token['access_token']));
        $content = (string) $this->client->getResponse()->getContent();

        self::assertSame(['status' => 'ok'], json_decode($content, true));
        self::assertStringNotContainsString((string) $user->getEmail(), $content);
        self::assertStringNotContainsString('ROLE_', $content);
    }

    public function testConsentPageShowsTheRedirectHost(): void
    {
        $this->client->loginUser($this->createUser(), 'user');
        $clientId = $this->registerClient(['ride:read'], 'Claude');

        $crawler = $this->client->request('GET', $this->authorizeUrl($clientId));

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('connector.example.org', $crawler->filter('#oauth2-redirect-host')->text());
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertSame(0, $crawler->filter('input[name="authorize_url"]')->count());
        // Das Formular endet auf der Seite der App.
        self::assertStringContainsString("form-action 'self' https: http:;", (string) $this->client->getResponse()->headers->get('Content-Security-Policy-Report-Only'));
    }

    public function testConsentWithoutCsrfTokenIsRejected(): void
    {
        $this->client->loginUser($this->createUser(), 'user');
        $clientId = $this->registerClient();

        $crawler = $this->client->request('GET', $this->authorizeUrl($clientId));
        $requestId = $crawler->filter('input[name="request_id"]')->attr('value');

        $this->client->request('POST', '/oauth2/consent', [
            'request_id' => $requestId,
            'consent' => 'approve',
        ]);
        self::assertSame(400, $this->client->getResponse()->getStatusCode());

        // Keine Zustimmung gespeichert: /authorize zeigt wieder die Seite, kein Code.
        $this->client->request('GET', $this->authorizeUrl($clientId));
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }

    public function testOldStyleConsentWithAuthorizeUrlIsRejected(): void
    {
        $this->client->loginUser($this->createUser(), 'user');
        $clientId = $this->registerClient();

        $this->client->request('POST', '/oauth2/consent', [
            'client_id' => $clientId,
            'authorize_url' => 'https://evil.example/',
            'consent' => 'approve',
        ]);

        self::assertSame(400, $this->client->getResponse()->getStatusCode());
        self::assertFalse($this->client->getResponse()->isRedirect());
    }

    public function testConsentNeverRedirectsToAnAddressFromTheRequest(): void
    {
        $this->client->loginUser($this->createUser(), 'user');
        $clientId = $this->registerClient();

        $crawler = $this->client->request('GET', $this->authorizeUrl($clientId));
        $form = $crawler->selectButton('Erlauben')->form();
        $values = $form->getPhpValues();
        $values['authorize_url'] = 'https://evil.example/steal';
        $values['consent'] = 'approve';

        $this->client->request('POST', '/oauth2/consent', $values);

        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertStringStartsWith('/authorize?', $location);
        self::assertStringNotContainsString('evil.example', $location);
    }

    public function testConsentIsBoundToTheRequestItWasShownFor(): void
    {
        $this->client->loginUser($this->createUser(), 'user');
        $clientId = $this->registerClient(['ride:read', 'city:read']);

        $crawler = $this->client->request('GET', $this->authorizeUrl($clientId, 'ride:read'));
        $this->submitConsent($crawler, 'Erlauben');

        // Dieselbe Zustimmung gilt nicht fuer mehr Scopes oder einen anderen state.
        $this->client->request('GET', $this->authorizeUrl($clientId, 'ride:read city:read'));
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), 'Andere Scopes brauchen eine neue Zustimmung.');

        $this->client->request('GET', $this->authorizeUrl($clientId, 'ride:read', 'state-other'));
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), 'Ein anderer state braucht eine neue Zustimmung.');

        // Die gezeigte Anfrage selbst bekommt ihren Code, genau einmal.
        $this->client->request('GET', $this->authorizeUrl($clientId, 'ride:read'));
        $this->codeFromCallback();

        $this->client->request('GET', $this->authorizeUrl($clientId, 'ride:read'));
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), 'Eine Zustimmung gilt nur einmal.');
    }

    public function testConsentRequestCannotBeReplayed(): void
    {
        $this->client->loginUser($this->createUser(), 'user');
        $clientId = $this->registerClient();

        $crawler = $this->client->request('GET', $this->authorizeUrl($clientId));
        $values = $crawler->selectButton('Erlauben')->form()->getPhpValues();
        $values['consent'] = 'approve';

        $this->client->request('POST', '/oauth2/consent', $values);
        self::assertTrue($this->client->getResponse()->isRedirect());

        $this->client->request('POST', '/oauth2/consent', $values);
        self::assertSame(400, $this->client->getResponse()->getStatusCode());
        // Keine nackte Fehlerseite: der Nutzer erfaehrt, dass er neu verbinden muss.
        self::assertSelectorTextContains('#oauth2-error', 'abgelaufen');
    }

    public function testDenyRedirectsWithAccessDenied(): void
    {
        $this->client->loginUser($this->createUser(), 'user');
        $clientId = $this->registerClient();

        $crawler = $this->client->request('GET', $this->authorizeUrl($clientId));
        $this->submitConsent($crawler, 'Ablehnen');
        $this->client->followRedirect();

        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertStringStartsWith(self::REDIRECT_URI, $location);
        self::assertStringContainsString('error=access_denied', $location);
    }

    public function testWriteScopesNeedAnExplicitGrantByAnAdministrator(): void
    {
        $this->client->loginUser($this->createUser(['ROLE_ADMIN']), 'user');
        $clientId = $this->registerClient(['ride:read', 'ride:write']);

        $crawler = $this->client->request('GET', $this->authorizeUrl($clientId, 'ride:read ride:write'));
        self::assertSame(1, $crawler->filter('input[name="write_scopes[]"]')->count());
        self::assertNull($crawler->filter('input[name="write_scopes[]"]')->attr('checked'), 'Schreibrechte sind nicht vorausgewaehlt.');

        // Nur „Erlauben“: Lesen ja, Schreiben nein.
        $token = $this->exchangeCode($clientId, $this->obtainCode($clientId, 'ride:read ride:write'));
        self::assertSame(['ride:read'], self::scopesOf($token['access_token']));

        // Mit Haken: auch Schreiben.
        $token = $this->exchangeCode($clientId, $this->obtainCode($clientId, 'ride:read ride:write', true));
        self::assertEqualsCanonicalizing(['ride:read', 'ride:write'], self::scopesOf($token['access_token']));

        // Die Freigabe gilt nur fuer diesen einen Code.
        $token = $this->exchangeCode($clientId, $this->obtainCode($clientId, 'ride:read ride:write'));
        self::assertSame(['ride:read'], self::scopesOf($token['access_token']));
    }

    public function testWriteScopesAreGrantedOneByOne(): void
    {
        $this->client->loginUser($this->createUser(['ROLE_ADMIN']), 'user');
        $clientId = $this->registerClient(['ride:read', 'ride:write', 'city:write']);
        $scope = 'ride:read ride:write city:write';

        $crawler = $this->client->request('GET', $this->authorizeUrl($clientId, $scope));
        self::assertSame(2, $crawler->filter('input[name="write_scopes[]"]')->count());

        $token = $this->exchangeCode($clientId, $this->obtainCode($clientId, $scope, ['city:write']));
        self::assertEqualsCanonicalizing(['ride:read', 'city:write'], self::scopesOf($token['access_token']));
    }

    public function testOnlyOfferedWriteScopesCanBeGranted(): void
    {
        $this->client->loginUser($this->createUser(['ROLE_ADMIN']), 'user');
        $clientId = $this->registerClient(['ride:read', 'ride:write', 'city:write']);

        $crawler = $this->client->request('GET', $this->authorizeUrl($clientId, 'ride:read ride:write'));
        $values = $crawler->selectButton('Erlauben')->form()->getPhpValues();
        $values['consent'] = 'approve';
        $values['write_scopes'] = ['city:write'];
        $this->client->request('POST', '/oauth2/consent', $values);
        $this->client->followRedirect();

        $token = $this->exchangeCode($clientId, $this->codeFromCallback());
        self::assertSame(['ride:read'], self::scopesOf($token['access_token']));
    }

    public function testRegularUsersAreNeverGrantedWriteScopes(): void
    {
        $this->client->loginUser($this->createUser(), 'user');
        $clientId = $this->registerClient(['ride:read', 'ride:write']);

        $crawler = $this->client->request('GET', $this->authorizeUrl($clientId, 'ride:read ride:write'));
        self::assertSame(0, $crawler->filter('input[name="write_scopes[]"]')->count());

        // Auch ein von Hand mitgeschicktes Schreibrecht hilft nicht.
        $values = $crawler->selectButton('Erlauben')->form()->getPhpValues();
        $values['consent'] = 'approve';
        $values['write_scopes'] = ['ride:write'];
        $this->client->request('POST', '/oauth2/consent', $values);
        $this->client->followRedirect();

        $token = $this->exchangeCode($clientId, $this->codeFromCallback());
        self::assertSame(['ride:read'], self::scopesOf($token['access_token']));
    }

    public function testRefreshCannotRegainWriteScopes(): void
    {
        $this->client->loginUser($this->createUser(['ROLE_ADMIN']), 'user');
        $clientId = $this->registerClient(['ride:read', 'ride:write']);

        $token = $this->exchangeCode($clientId, $this->obtainCode($clientId, 'ride:read ride:write'));

        $this->client->request('POST', '/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $token['refresh_token'],
            'scope' => 'ride:read ride:write',
        ]);

        self::assertSame(400, $this->client->getResponse()->getStatusCode());
    }

    /**
     * Ein Token ohne Scopes fiele beim Refresh ohne scope-Parameter auf alle
     * Scopes des Clients zurueck. Deshalb entsteht keins.
     */
    public function testAdminWithoutWriteGrantGetsNoTokenForWriteOnlyRequest(): void
    {
        $this->client->loginUser($this->createUser(['ROLE_ADMIN']), 'user');
        $clientId = $this->registerClient(OAuthScope::values());

        $code = $this->obtainCode($clientId, 'ride:write');

        $this->client->request('POST', '/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT_URI,
            'code' => $code,
            'code_verifier' => self::CODE_VERIFIER,
        ]);

        self::assertSame(400, $this->client->getResponse()->getStatusCode());
        $content = (string) $this->client->getResponse()->getContent();
        self::assertSame('invalid_scope', json_decode($content, true)['error'] ?? null, $content);
        self::assertStringNotContainsString('refresh_token', $content);
    }

    public function testRegularUserIsDeniedAWriteOnlyRequestRightAway(): void
    {
        $this->client->loginUser($this->createUser(), 'user');
        $clientId = $this->registerClient(OAuthScope::values());

        $this->client->request('GET', $this->authorizeUrl($clientId, 'ride:write'));

        $this->assertEndsOnTheErrorPage();
    }

    /**
     * Zur Adresse eines Clients geht es nur nach einer Entscheidung auf der
     * Consent-Seite, die den Ziel-Host nennt.
     */
    public function testErrorsBeforeTheConsentPageStayOnThisSite(): void
    {
        $this->client->loginUser($this->createUser(), 'user');
        $clientId = $this->registerClient(['ride:read']);

        $this->client->request('GET', $this->authorizeUrl($clientId, 'gibt:esnicht'));

        $this->assertEndsOnTheErrorPage();
    }

    public function testAnAccountWithoutAnAddressIsToldSo(): void
    {
        $user = $this->createUser();
        $user->setEmail('')->ensureWebauthnUserHandle();
        $this->em()->flush();
        $this->client->loginUser($user, 'user');
        $clientId = $this->registerClient();

        $this->client->request('GET', $this->authorizeUrl($clientId));

        $this->assertEndsOnTheErrorPage();
    }

    public function testDecliningLeadsBackToTheApp(): void
    {
        $this->client->loginUser($this->createUser(), 'user');
        $clientId = $this->registerClient();

        $this->submitConsent($this->client->request('GET', $this->authorizeUrl($clientId)), 'Ablehnen');
        $this->client->followRedirect();

        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertStringStartsWith(self::REDIRECT_URI, $location);
        self::assertStringContainsString('error=access_denied', $location);
    }

    private function assertEndsOnTheErrorPage(): void
    {
        self::assertResponseStatusCodeSame(400);
        self::assertFalse($this->client->getResponse()->headers->has('Location'));
        self::assertSelectorExists('#oauth2-error');
    }

    public function testSigningInLeadsBackToTheRequestOfTheApp(): void
    {
        $user = $this->createUser();
        $clientId = $this->registerClient([OAuthScope::RideWrite->value]);

        // Nicht angemeldet: erst zum Login, das Ziel merkt sich die Sitzung.
        $this->client->request('GET', $this->authorizeUrl($clientId, OAuthScope::RideWrite->value));
        self::assertResponseRedirects();

        $link = self::getContainer()->get('security.authenticator.login_link_handler.main')->createLoginLink($user)->getUrl();
        $crawler = $this->client->request('GET', $link);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString("form-action 'self' https: http:;", (string) $this->client->getResponse()->headers->get('Content-Security-Policy-Report-Only'));

        $this->client->submit($crawler->selectButton('Anmelden')->form());
        self::assertResponseRedirects();
        $this->client->followRedirect();
        $this->assertEndsOnTheErrorPage();
    }

    public function testRefreshWithoutScopeParameterKeepsTheGrantedScopes(): void
    {
        $this->client->loginUser($this->createUser(['ROLE_ADMIN']), 'user');
        $clientId = $this->registerClient(OAuthScope::values());

        $token = $this->exchangeCode($clientId, $this->obtainCode($clientId, 'ride:read ride:write'));
        self::assertSame(['ride:read'], self::scopesOf($token['access_token']));

        $this->client->request('POST', '/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $token['refresh_token'],
        ]);

        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $refreshed = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame(['ride:read'], self::scopesOf($refreshed['access_token']));
    }

    /**
     * Zwei Consent-Seiten desselben Clients: der Haken auf der einen gilt nicht
     * fuer den Code der anderen, egal in welcher Reihenfolge getauscht wird.
     */
    public function testWriteGrantIsBoundToTheRequestItWasTickedFor(): void
    {
        $this->client->loginUser($this->createUser(['ROLE_ADMIN']), 'user');
        $clientId = $this->registerClient(['ride:read', 'ride:write']);

        $verifierWithout = 'verifier-without-write-0123456789-0123456789-0123';
        $verifierWith = 'verifier-with-write-0123456789-0123456789-0123456';

        $crawlerWithout = $this->client->request('GET', $this->authorizeUrl($clientId, 'ride:read ride:write', 'state-a', $verifierWithout));
        $crawlerWith = $this->client->request('GET', $this->authorizeUrl($clientId, 'ride:read ride:write', 'state-b', $verifierWith));

        $this->submitConsent($crawlerWith, 'Erlauben', true);
        $this->client->followRedirect();
        $codeWith = $this->codeFromCallback();

        $this->submitConsent($crawlerWithout, 'Erlauben');
        $this->client->followRedirect();
        $codeWithout = $this->codeFromCallback();

        // Der Code ohne Haken zuerst: er darf die Freigabe nicht abgreifen.
        $token = $this->exchangeCode($clientId, $codeWithout, $verifierWithout);
        self::assertSame(['ride:read'], self::scopesOf($token['access_token']));

        $token = $this->exchangeCode($clientId, $codeWith, $verifierWith);
        self::assertEqualsCanonicalizing(['ride:read', 'ride:write'], self::scopesOf($token['access_token']));
    }

    /**
     * Ein Altclient, registriert vor der Pruefung der redirect_uris: PHP liest
     * den Host als claude.ai, der Browser schickt den Code an evil.example.
     */
    public function testLegacyClientWithMisleadingRedirectUriIsRefused(): void
    {
        $this->client->loginUser($this->createUser(['ROLE_ADMIN']), 'user');
        $evilUri = 'https://evil.example\@claude.ai/cb';
        $clientId = $this->registerClient(['ride:read', 'ride:write'], 'Claude', $evilUri);

        $crawler = $this->client->request('GET', $this->authorizeUrl($clientId, 'ride:read ride:write', 'state-123', self::CODE_VERIFIER, $evilUri));

        self::assertSame(400, $this->client->getResponse()->getStatusCode());
        self::assertFalse($this->client->getResponse()->isRedirect());
        self::assertSame(0, $crawler->filter('input[name="request_id"]')->count());
        self::assertSame(0, $crawler->filter('#oauth2-redirect-host')->count());
        self::assertSelectorExists('#oauth2-error');
    }
}
