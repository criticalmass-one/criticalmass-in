<?php declare(strict_types=1);

namespace Tests\OAuth2;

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
        self::assertSame(1, $crawler->filter('input[name="grant_write"]')->count());
        self::assertNull($crawler->filter('input[name="grant_write"]')->attr('checked'), 'Schreibrechte sind nicht vorausgewaehlt.');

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

    public function testRegularUsersAreNeverGrantedWriteScopes(): void
    {
        $this->client->loginUser($this->createUser(), 'user');
        $clientId = $this->registerClient(['ride:read', 'ride:write']);

        $crawler = $this->client->request('GET', $this->authorizeUrl($clientId, 'ride:read ride:write'));
        self::assertSame(0, $crawler->filter('input[name="grant_write"]')->count());

        // Auch ein von Hand mitgeschicktes grant_write hilft nicht.
        $values = $crawler->selectButton('Erlauben')->form()->getPhpValues();
        $values['consent'] = 'approve';
        $values['grant_write'] = '1';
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
}
