<?php declare(strict_types=1);

namespace Tests\OAuth2;

/**
 * „Verbundene Apps“ im Profil: Übersicht und Widerruf erteilter OAuth2-Zugriffe
 * (Fund F5). Vorher ließ sich ein einmal erteilter Zugriff nur über das
 * Ablaufen des Refresh-Tokens (ein Monat, rotierend) beenden.
 */
final class ConnectedAppsTest extends AbstractOAuth2FlowTestCase
{
    public function testConnectedAppIsListedAndCanBeRevoked(): void
    {
        $user = $this->createUser();
        $this->client->loginUser($user, 'user');
        $clientId = $this->registerClient(['ride:read'], 'Claude');

        $token = $this->exchangeCode($clientId, $this->obtainCode($clientId));
        self::assertSame(200, $this->health($token['access_token']));

        $crawler = $this->client->request('GET', '/profile/connected-apps');
        self::assertResponseIsSuccessful();
        $entry = $crawler->filter('#connected-app-' . $clientId);
        self::assertCount(1, $entry);
        self::assertStringContainsString('Claude', $entry->text());
        self::assertStringContainsString('connector.example.org', $entry->text());

        $this->client->submit($entry->selectButton('Widerrufen')->form());
        self::assertResponseRedirects('/profile/connected-apps');

        // Access-Token tot …
        self::assertSame(401, $this->health($token['access_token']));

        // … und das Refresh-Token auch.
        $this->client->request('POST', '/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $token['refresh_token'],
        ]);
        self::assertSame(400, $this->client->getResponse()->getStatusCode());

        $crawler = $this->client->request('GET', '/profile/connected-apps');
        self::assertCount(0, $crawler->filter('#connected-app-' . $clientId));
    }

    public function testSigningOutOtherDevicesRevokesConnectedApps(): void
    {
        $user = $this->createUser();
        $this->client->loginUser($user, 'user');
        $clientId = $this->registerClient();
        $token = $this->exchangeCode($clientId, $this->obtainCode($clientId));
        self::assertSame(200, $this->health($token['access_token']));

        $crawler = $this->client->request('GET', '/profile/');
        $this->client->submit($crawler->selectButton('Auf allen anderen Geräten abmelden')->form());
        self::assertResponseRedirects('/profile/');

        self::assertSame(401, $this->health($token['access_token']));
        $this->client->request('POST', '/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $token['refresh_token'],
        ]);
        self::assertSame(400, $this->client->getResponse()->getStatusCode());
    }

    public function testABlockedAccountCannotUseItsConnectedApps(): void
    {
        $user = $this->createUser();
        $this->client->loginUser($user, 'user');
        $clientId = $this->registerClient();
        $token = $this->exchangeCode($clientId, $this->obtainCode($clientId));

        $this->em()->getConnection()->executeStatement('UPDATE app_user SET blocked_at = now() WHERE id = ?', [$user->getId()]);
        $this->em()->clear();

        self::assertSame(401, $this->health($token['access_token']));
    }

    public function testRevokeNeedsAValidCsrfToken(): void
    {
        $user = $this->createUser();
        $this->client->loginUser($user, 'user');
        $clientId = $this->registerClient();

        $token = $this->exchangeCode($clientId, $this->obtainCode($clientId));

        $this->client->request('POST', '/profile/connected-apps/' . $clientId . '/revoke', ['_token' => 'falsch']);
        self::assertResponseRedirects('/profile/connected-apps');

        self::assertSame(200, $this->health($token['access_token']));
    }

    public function testRevokeOnlyAffectsTheCurrentUser(): void
    {
        $clientId = $this->registerClient();

        $victim = $this->createUser();
        $this->client->loginUser($victim, 'user');
        $victimToken = $this->exchangeCode($clientId, $this->obtainCode($clientId));

        $other = $this->createUser();
        $this->client->loginUser($other, 'user');

        // Der andere Nutzer sieht die App des ersten nicht …
        $crawler = $this->client->request('GET', '/profile/connected-apps');
        self::assertCount(0, $crawler->filter('#connected-app-' . $clientId));

        // Verbindet er dieselbe App selbst und widerruft sie, trifft das nur ihn.
        $otherToken = $this->exchangeCode($clientId, $this->obtainCode($clientId));
        $crawler = $this->client->request('GET', '/profile/connected-apps');
        $this->client->submit($crawler->filter('#connected-app-' . $clientId)->selectButton('Widerrufen')->form());

        self::assertSame(401, $this->health($otherToken['access_token']));
        self::assertSame(200, $this->health($victimToken['access_token']));
    }

    public function testPageRequiresLogin(): void
    {
        $this->client->request('GET', '/profile/connected-apps');

        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
    }
}
