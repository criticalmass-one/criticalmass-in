<?php declare(strict_types=1);

namespace Tests\OAuth2;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use League\Bundle\OAuth2ServerBundle\Manager\ClientManagerInterface;
use League\Bundle\OAuth2ServerBundle\Model\Client;
use League\Bundle\OAuth2ServerBundle\ValueObject\Grant;
use League\Bundle\OAuth2ServerBundle\ValueObject\RedirectUri;
use League\Bundle\OAuth2ServerBundle\ValueObject\Scope;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Gemeinsame Helfer für den Authorization-Code-+PKCE-Flow, wie ihn ein
 * MCP-Connector (ChatGPT/Claude) als public Client nutzt.
 *
 * Jede Testmethode läuft in einer Transaktion, die am Ende zurückrollt: Clients
 * und Tokens liegen (wie in Produktion) in der Datenbank.
 */
abstract class AbstractOAuth2FlowTestCase extends WebTestCase
{
    protected const string REDIRECT_URI = 'https://connector.example.org/callback';
    protected const string CODE_VERIFIER = 'mcp-poc-verifier-0123456789-0123456789-0123456789';

    protected KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        // Session und Transaktion müssen über alle Requests bestehen.
        $this->client->disableReboot();
        $this->em()->getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $connection = $this->em()->getConnection();

        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        }

        parent::tearDown();
    }

    protected function em(): EntityManagerInterface
    {
        return $this->client->getContainer()->get('doctrine')->getManager();
    }

    /**
     * @param list<string> $roles
     */
    protected function createUser(array $roles = ['ROLE_USER']): User
    {
        $user = new User();
        $user->setUsername('oauth-tester');
        $user->setEmail(uniqid('oauth-', true) . '@example.org');
        $user->setRoles($roles);
        $user->setEnabled(true);

        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    /**
     * @param list<string> $scopes
     */
    protected function registerClient(array $scopes = ['ride:read'], string $name = 'MCP Connector', string $redirectUri = self::REDIRECT_URI): string
    {
        /** @var ClientManagerInterface $clientManager */
        $clientManager = $this->client->getContainer()->get(ClientManagerInterface::class);

        $identifier = 'mcp-test-' . bin2hex(random_bytes(6));
        $oauthClient = new Client($name, $identifier, null);
        $oauthClient->setActive(true);
        $oauthClient->setGrants(new Grant('authorization_code'), new Grant('refresh_token'));
        $oauthClient->setRedirectUris(new RedirectUri($redirectUri));
        $oauthClient->setScopes(...array_map(static fn (string $scope): Scope => new Scope($scope), $scopes));
        $clientManager->save($oauthClient);

        return $identifier;
    }

    protected function authorizeUrl(
        string $clientId,
        string $scope = 'ride:read',
        string $state = 'state-123',
        string $codeVerifier = self::CODE_VERIFIER,
        string $redirectUri = self::REDIRECT_URI,
    ): string {
        $codeChallenge = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');

        return '/authorize?' . http_build_query([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'scope' => $scope,
            'state' => $state,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
        ]);
    }

    /**
     * Ruft /authorize auf, stimmt zu und liefert den Code aus dem Rücksprung.
     *
     * @param bool|list<string> $grantWrite
     */
    protected function obtainCode(string $clientId, string $scope = 'ride:read', bool|array $grantWrite = false): string
    {
        $crawler = $this->client->request('GET', $this->authorizeUrl($clientId, $scope));
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        $this->submitConsent($crawler, 'Erlauben', $grantWrite);
        self::assertTrue($this->client->getResponse()->isRedirect());

        $this->client->followRedirect();

        return $this->codeFromCallback();
    }

    /**
     * @param bool|list<string> $grantWrite alle Schreibrechte ankreuzen, keins oder nur die genannten
     */
    protected function submitConsent(Crawler $crawler, string $button, bool|array $grantWrite = false): void
    {
        $form = $crawler->selectButton($button)->form();

        foreach ($form->all() as $field) {
            if (!$field instanceof ChoiceFormField || !str_starts_with($field->getName(), 'write_scopes[')) {
                continue;
            }

            if (true === $grantWrite || (\is_array($grantWrite) && [] !== array_intersect($field->availableOptionValues(), $grantWrite))) {
                $field->tick();
            }
        }

        $this->client->submit($form);
    }

    protected function codeFromCallback(): string
    {
        $response = $this->client->getResponse();
        self::assertTrue($response->isRedirect(), 'erwarteter Redirect zur redirect_uri');
        $location = (string) $response->headers->get('Location');
        self::assertStringStartsWith(self::REDIRECT_URI, $location);

        parse_str((string) parse_url($location, PHP_URL_QUERY), $callbackParams);
        self::assertArrayHasKey('code', $callbackParams);

        return (string) $callbackParams['code'];
    }

    /**
     * @return array<string, mixed>
     */
    protected function exchangeCode(string $clientId, string $code, string $codeVerifier = self::CODE_VERIFIER): array
    {
        $this->client->request('POST', '/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT_URI,
            'code' => $code,
            'code_verifier' => $codeVerifier,
        ]);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

        $token = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($token);

        return $token;
    }

    /**
     * @return list<string>
     */
    protected static function scopesOf(string $accessToken): array
    {
        $payload = json_decode(base64_decode(strtr(explode('.', $accessToken)[1], '-_', '+/')), true, 512, JSON_THROW_ON_ERROR);

        return array_values($payload['scopes'] ?? []);
    }

    protected function health(string $accessToken): int
    {
        $this->client->request('GET', '/mcp/health', [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $accessToken,
        ]);

        return $this->client->getResponse()->getStatusCode();
    }
}
