<?php declare(strict_types=1);

namespace Tests\OAuth2;

use App\OAuth2\ConnectedApps;
use App\OAuth2\TokenIssueLock;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use League\Bundle\OAuth2ServerBundle\Service\CredentialsRevokerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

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

    public function testABlockedAccountCannotRenewItsTokens(): void
    {
        $user = $this->createUser();
        $this->client->loginUser($user, 'user');
        $clientId = $this->registerClient();
        $token = $this->exchangeCode($clientId, $this->obtainCode($clientId));

        $this->em()->getConnection()->executeStatement('UPDATE app_user SET blocked_at = now() WHERE id = ?', [$user->getId()]);
        $this->em()->clear();

        $this->client->request('POST', '/token', ['grant_type' => 'refresh_token', 'client_id' => $clientId, 'refresh_token' => $token['refresh_token']]);

        self::assertResponseStatusCodeSame(400);
        self::assertSame('invalid_grant', json_decode((string) $this->client->getResponse()->getContent(), true)['error'] ?? null);
    }

    public function testBlockingAnAccountRevokesItsConnectedApps(): void
    {
        $user = $this->createUser();
        $this->client->loginUser($user, 'user');
        $clientId = $this->registerClient();
        $token = $this->exchangeCode($clientId, $this->obtainCode($clientId));

        $application = new Application($this->client->getKernel());

        foreach ([[], ['--unblock' => true]] as $options) {
            (new CommandTester($application->find('criticalmass:user:block')))->execute(['user' => '#' . $user->getId()] + $options);
        }

        $this->em()->clear();
        self::assertSame(401, $this->health($token['access_token']));
        $this->client->request('POST', '/token', ['grant_type' => 'refresh_token', 'client_id' => $clientId, 'refresh_token' => $token['refresh_token']]);
        self::assertResponseStatusCodeSame(400);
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

    /**
     * Eine zweite Verbindung haelt die Sperre; die eigene wartet hoechstens kurz.
     */
    private function holdLock(string $function): Connection
    {
        $own = $this->em()->getConnection();
        $second = DriverManager::getConnection($own->getParams());
        $second->executeStatement(sprintf('SELECT %s(hashtextextended(?, 0))', $function), [TokenIssueLock::KEY]);
        $own->executeStatement("SET LOCAL lock_timeout = '200ms'");

        return $second;
    }

    public function testRevokingWaitsForTokenRequestsInProgress(): void
    {
        $user = $this->createUser();
        $clientId = $this->registerClient();
        $second = $this->holdLock('pg_advisory_lock_shared');

        try {
            $this->expectException(DriverException::class);
            static::getContainer()->get(ConnectedApps::class)->revoke($user, $clientId);
        } finally {
            $second->close();
        }
    }

    public function testRevokingEverythingWaitsForTokenRequestsInProgress(): void
    {
        $user = $this->createUser();
        $second = $this->holdLock('pg_advisory_lock_shared');

        try {
            $this->expectException(DriverException::class);
            static::getContainer()->get(CredentialsRevokerInterface::class)->revokeCredentialsForUser($user);
        } finally {
            $second->close();
        }
    }

    public function testTokenRequestsWaitForARevocationInProgress(): void
    {
        $user = $this->createUser();
        $this->client->loginUser($user, 'user');
        $clientId = $this->registerClient();
        $code = $this->obtainCode($clientId);
        $second = $this->holdLock('pg_advisory_lock');
        $this->client->catchExceptions(false);

        try {
            $this->expectException(DriverException::class);
            $this->exchangeCode($clientId, $code);
        } finally {
            $second->close();
        }
    }

    public function testTokenRequestsDoNotWaitForEachOther(): void
    {
        $user = $this->createUser();
        $this->client->loginUser($user, 'user');
        $clientId = $this->registerClient();
        $code = $this->obtainCode($clientId);
        $second = $this->holdLock('pg_advisory_lock_shared');

        try {
            self::assertSame(200, $this->health($this->exchangeCode($clientId, $code)['access_token']));
        } finally {
            $second->close();
        }
    }
}
