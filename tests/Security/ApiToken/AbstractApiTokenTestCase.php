<?php declare(strict_types=1);

namespace Tests\Security\ApiToken;

use App\Criticalmass\ApiToken\ApiTokenDailyLimit;
use App\Entity\ApiToken;
use App\Entity\User;
use App\Security\ApiToken\ApiScope;
use App\Security\ApiToken\ApiTokenVariant;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\RateLimiter\LimiterInterface;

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
        $container->get('limiter.api_token_failure')->create('127.0.0.1')->reset();

        foreach ([self::USER, self::OTHER_USER, self::ADMIN] as $email) {
            $container->get('limiter.api_token_request')->create((string) $this->user($email)->getId())->reset();

            foreach (['create_city', 'create_cycle', 'create_ride', 'create_subride', 'ride_change'] as $limiter) {
                $container->get('limiter.' . $limiter)->create('user-' . $this->user($email)->getId())->reset();
            }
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
    protected function createApiToken(array $requested, ?array $granted = null, string $email = self::USER, ApiTokenVariant $variant = ApiTokenVariant::ReadWrite): array
    {
        $apiToken = (new ApiToken($this->user($email)))
            ->setName('Testprogramm')
            ->setPurpose('Auswertung')
            ->setRequestedScopes($requested)
            ->setVariant($variant);
        $plainToken = $apiToken->generate();

        if (null !== $granted) {
            $apiToken->decide($granted, $this->user(self::ADMIN));
        }

        $this->em()->persist($apiToken);
        $this->em()->flush();

        // Die Zaehler ueberdauern den Lauf, die Nummern der Tokens nicht.
        $this->dailyLimiter($apiToken)->reset();

        return [$apiToken, $plainToken];
    }

    protected function dailyLimiter(ApiToken $apiToken): LimiterInterface
    {
        return static::getContainer()
            ->get('limiter.api_token_daily_' . $apiToken->getVariant()->value)
            ->create(ApiTokenDailyLimit::key($apiToken, new \DateTimeImmutable('now', new \DateTimeZone('Europe/Berlin'))));
    }

    /** Aufrufe, die heute noch frei sind. */
    protected function remainingCalls(ApiToken $apiToken): int
    {
        return $this->dailyLimiter($apiToken)->consume(0)->getRemainingTokens();
    }

    /** @param array<string, mixed>|null $payload */
    protected function api(string $method, string $path, ?string $plainToken = null, ?array $payload = null): int
    {
        $this->client->request($method, $path, [], [], null === $plainToken ? [] : ['HTTP_AUTHORIZATION' => 'Bearer ' . $plainToken], null === $payload ? null : (string) json_encode($payload));

        return $this->client->getResponse()->getStatusCode();
    }
}
