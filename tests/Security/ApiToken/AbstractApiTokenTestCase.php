<?php declare(strict_types=1);

namespace Tests\Security\ApiToken;

use App\Entity\ApiToken;
use App\Entity\User;
use App\Security\ApiToken\ApiScope;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Jeder Test laeuft in einer Transaktion, die am Ende zurueckgerollt wird.
 */
abstract class AbstractApiTokenTestCase extends WebTestCase
{
    protected const string USER = 'testuser@criticalmass.in';
    protected const string OTHER_USER = 'cyclist@criticalmass.in';
    protected const string ADMIN = 'admin@criticalmass.in';
    private const string ENFORCED = 'API_SCOPES_ENFORCED';

    protected KernelBrowser $client;

    protected function setUp(): void
    {
        $this->boot(false);
    }

    protected function tearDown(): void
    {
        $this->rollBack();
        unset($_ENV[self::ENFORCED], $_SERVER[self::ENFORCED]);

        parent::tearDown();
    }

    protected function boot(bool $enforced): void
    {
        $_ENV[self::ENFORCED] = $_SERVER[self::ENFORCED] = $enforced ? '1' : '0';

        if (static::$booted) {
            $this->rollBack();
            static::ensureKernelShutdown();
        }

        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->connection()->beginTransaction();

        // Die Antragsdrosseln ueberdauern den Testlauf (var/cache/test); die
        // Transaktion rollt sie nicht mit zurueck.
        $container = static::getContainer();
        $container->get('limiter.api_token_request_mail')->create('all')->reset();

        foreach ([self::USER, self::OTHER_USER, self::ADMIN] as $email) {
            $container->get('limiter.api_token_request')->create((string) $this->user($email)->getId())->reset();
        }
    }

    private function rollBack(): void
    {
        if ($this->connection()->isTransactionActive()) {
            $this->connection()->rollBack();
        }
    }

    protected function em(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }

    protected function connection(): Connection
    {
        return $this->em()->getConnection();
    }

    protected function user(string $email): User
    {
        $user = $this->em()->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    /**
     * @param list<ApiScope>      $requested
     * @param list<ApiScope>|null $granted   null = noch nicht entschieden
     *
     * @return array{ApiToken, string}
     */
    protected function createApiToken(array $requested, ?array $granted = null, string $email = self::USER): array
    {
        $apiToken = (new ApiToken($this->user($email)))
            ->setName('Testprogramm')
            ->setPurpose('Auswertung')
            ->setRequestedScopes($requested);
        $plainToken = $apiToken->generate();

        if (null !== $granted) {
            $apiToken->decide($granted, $this->user(self::ADMIN));
        }

        $this->em()->persist($apiToken);
        $this->em()->flush();

        return [$apiToken, $plainToken];
    }

    /** @param array<string, mixed>|null $payload */
    protected function api(string $method, string $path, ?string $plainToken = null, ?array $payload = null): int
    {
        $this->client->request($method, $path, [], [], null === $plainToken ? [] : ['HTTP_AUTHORIZATION' => 'Bearer ' . $plainToken], null === $payload ? null : (string) json_encode($payload));

        return $this->client->getResponse()->getStatusCode();
    }
}
