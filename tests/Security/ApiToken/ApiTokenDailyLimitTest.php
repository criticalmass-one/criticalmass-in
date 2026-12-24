<?php declare(strict_types=1);

namespace Tests\Security\ApiToken;

use App\Criticalmass\ApiToken\ApiTokenDailyLimit;
use App\Entity\ApiToken;
use App\EventSubscriber\ApiAccessSubscriber;
use App\Security\ApiToken\ApiAccess;
use App\Security\ApiToken\ApiScope;
use App\Security\ApiToken\ApiTokenAuthenticator;
use App\Security\ApiToken\ApiTokenVariant;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bridge\PhpUnit\ClockMock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Process\Process;

/**
 * Tagesgrenzen beider Varianten; die nur lesende schreibt nie.
 */
final class ApiTokenDailyLimitTest extends AbstractApiTokenTestCase
{
    protected function boot(bool $enforced): void
    {
        parent::boot($enforced);

        static::getContainer()->get('limiter.api_token_failure')->create('127.0.0.1')->reset();
    }

    protected function tearDown(): void
    {
        ClockMock::withClockMock(false);
        static::getContainer()->get('limiter.api_token_failure')->create('127.0.0.1')->reset();

        parent::tearDown();
    }

    private function at(string $berlinTime): void
    {
        ClockMock::withClockMock((new \DateTimeImmutable($berlinTime, new \DateTimeZone('Europe/Berlin')))->getTimestamp());
    }

    /** @return iterable<string, array{ApiTokenVariant, int}> */
    public static function variants(): iterable
    {
        yield 'lesen und schreiben' => [ApiTokenVariant::ReadWrite, 25000];
        yield 'nur lesen' => [ApiTokenVariant::ReadOnly, 1000];
    }

    #[DataProvider('variants')]
    public function testEveryCallCountsUntilTheDailyLimit(ApiTokenVariant $variant, int $limit): void
    {
        self::assertStringContainsString(number_format($limit, 0, ',', '.') . ' Abrufe pro Tag', $variant->label());

        foreach ([false, true] as $enforced) {
            $this->boot($enforced);
            [$apiToken, $token] = $this->createApiToken([ApiScope::RideRead, ApiScope::CityRead], [ApiScope::RideRead], variant: $variant);
            self::assertSame($limit, $this->remainingCalls($apiToken));

            // Lesend, schreibend, ohne Recht und, wo erlaubt, als Parameter.
            $calls = [['GET', '/api/ride', $token], ['PUT', '/api/hamburg/2031-01-01', $token]];

            if ($variant->allowsQueryParameter()) {
                $calls[] = ['GET', '/api/ride?token=' . $token, null];
            }

            foreach ($calls as [$method, $path, $header]) {
                self::assertSame('GET' === $method ? 200 : 403, $this->api($method, $path, $header));
            }

            self::assertSame($limit - \count($calls), $this->remainingCalls($apiToken));

            $this->dailyLimiter($apiToken)->consume($limit - \count($calls) - 1);
            self::assertSame(200, $this->api('GET', '/api/ride', $token));

            foreach ($calls as [$method, $path, $header]) {
                self::assertSame(429, $this->api($method, $path, $header));

                $seconds = (new \DateTimeImmutable('tomorrow', new \DateTimeZone('Europe/Berlin')))->getTimestamp() - time();
                self::assertEqualsWithDelta($seconds, (int) $this->client->getResponse()->headers->get('Retry-After'), 5);
            }
        }
    }

    #[DataProvider('variants')]
    public function testOnlyValidRequestsCount(ApiTokenVariant $variant, int $limit): void
    {
        [$apiToken, $token] = $this->createApiToken([ApiScope::RideRead], [ApiScope::RideRead], variant: $variant);

        self::assertSame(401, $this->api('GET', '/api/ride?token=' . $token . '&token=' . $token));
        self::assertSame(401, $this->api('GET', '/api/ride?token=' . $token, ApiToken::PREFIX . 'falsch'));
        self::assertSame(401, $this->api('POST', '/api/estimate?token=' . $token));
        $this->api('OPTIONS', '/api/ride', $token);

        if (!$variant->allowsQueryParameter()) {
            self::assertSame(401, $this->api('GET', '/api/ride?token=' . $token));
        }

        $this->connection()->executeStatement('UPDATE api_token SET revoked_at = NOW() WHERE id = ?', [$apiToken->getId()]);
        self::assertSame(401, $this->api('GET', '/api/ride', $token));
        self::assertSame($limit, $this->remainingCalls($apiToken));
    }

    public function testTheServiceTokenHasNoDailyLimit(): void
    {
        [$apiToken, $token] = $this->createApiToken([ApiScope::RideRead], [ApiScope::RideRead], variant: ApiTokenVariant::ReadOnly);
        $this->dailyLimiter($apiToken)->consume(1000);

        self::assertSame(429, $this->api('GET', '/api/ride', $token));
        $this->client->request('GET', '/api/ride', [], [], ['HTTP_X_CRITICALMASS_TOKEN' => 'test-service-token']);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }

    public function testTheOtherThrottlesStillApply(): void
    {
        [$apiToken, $token] = $this->createApiToken([ApiScope::RideRead], [ApiScope::RideRead]);

        foreach (['api_read' => ['GET', '/api/ride', 3000], 'api_write_token' => ['PUT', '/api/hamburg/2031-01-01', 120]] as $name => [$method, $path, $limit]) {
            $limiter = static::getContainer()->get('limiter.' . $name)->create('token-' . $apiToken->getId());
            $limiter->reset();
            $limiter->consume($limit);

            self::assertSame(429, $this->api($method, $path, $token), $name);
            self::assertSame(25000, $this->remainingCalls($apiToken));
            $limiter->reset();
        }
    }

    /** Der Zaehler darf nicht im Cache liegen, den ein Deploy leert. */
    #[DataProvider('variants')]
    public function testTheCounterIsStoredWithTheOtherThrottles(ApiTokenVariant $variant, int $limit): void
    {
        [$apiToken] = $this->createApiToken([ApiScope::RideRead], [ApiScope::RideRead], variant: $variant);
        static::getContainer()->get(ApiTokenDailyLimit::class)->consume($apiToken);
        self::assertSame($limit - 1, $this->remainingCalls($apiToken));

        static::getContainer()->get('cache.rate_limiter')->clear();
        self::assertSame($limit, $this->remainingCalls($apiToken));
    }

    public function testParallelRequestsStayWithinTheLimit(): void
    {
        [$apiToken] = $this->createApiToken([ApiScope::RideRead], [ApiScope::RideRead], variant: ApiTokenVariant::ReadOnly);
        $key = 'parallel-' . $apiToken->getId();
        $limiter = static::getContainer()->get('limiter.api_token_daily_read_only')->create($key);
        $limiter->reset();

        $code = <<<'PHP'
            require 'tests/bootstrap.php';
            $kernel = new App\Kernel('test', true);
            $kernel->boot();
            $factory = $kernel->getContainer()->get('test.service_container')->get('limiter.api_token_daily_read_only');
            for ($i = $accepted = 0; $i < 300; ++$i) {
                $accepted += (int) $factory->create($argv[1])->consume()->isAccepted();
            }
            echo '#', $accepted;
            PHP;

        $processes = [];

        for ($i = 0; $i < 4; ++$i) {
            $processes[$i] = new Process([\PHP_BINARY, '-d', 'memory_limit=-1', '-r', $code, '--', $key], \dirname(__DIR__, 3), timeout: 120);
            $processes[$i]->start();
        }

        $accepted = 0;

        foreach ($processes as $process) {
            $process->wait();
            self::assertMatchesRegularExpression('/#\d+$/', $process->getOutput(), $process->getErrorOutput());
            $accepted += (int) substr((string) strrchr($process->getOutput(), '#'), 1);
        }

        self::assertSame(1000, $accepted);
        $limiter->reset();
    }

    /** @return iterable<string, array{string, int}> Zeitpunkt in Berlin, Sekunden bis Mitternacht */
    public static function days(): iterable
    {
        yield 'Winter' => ['2026-12-24 23:59:00', 60];
        yield 'Sommer, in UTC noch der Vortag' => ['2026-07-02 00:30:00', 84600];
        yield 'Tag mit 25 Stunden' => ['2026-10-25 00:00:00', 90000];
        yield 'Tag mit 23 Stunden' => ['2027-03-28 00:00:00', 82800];
    }

    #[DataProvider('days')]
    public function testTheDayEndsAtMidnightInBerlin(string $time, int $retryAfter): void
    {
        [$apiToken] = $this->createApiToken([ApiScope::RideRead], [ApiScope::RideRead], variant: ApiTokenVariant::ReadOnly);
        $limit = static::getContainer()->get(ApiTokenDailyLimit::class);
        $berlinTime = new \DateTimeImmutable($time, new \DateTimeZone('Europe/Berlin'));

        foreach (['now', 'tomorrow'] as $day) {
            $limiters[$day] = static::getContainer()->get('limiter.api_token_daily_read_only')->create(ApiTokenDailyLimit::key($apiToken, $berlinTime->modify($day)));
            $limiters[$day]->reset();
        }

        $this->at($time);
        $limiters['now']->consume(999);
        self::assertNull($limit->consume($apiToken));

        self::assertSame($retryAfter, $limit->consume($apiToken));

        ClockMock::sleep($retryAfter - 1);
        self::assertSame(1, $limit->consume($apiToken));

        ClockMock::sleep(1);
        self::assertNull($limit->consume($apiToken));
        self::assertSame(999, $limiters['tomorrow']->consume(0)->getRemainingTokens());
    }

    /** An der Entity vorbei, die Schreibrechte schon beim Freigeben verwirft. */
    private function grantAllInDatabase(ApiToken $apiToken): void
    {
        $this->connection()->update('api_token', ['granted_scopes' => json_encode(array_column(ApiScope::cases(), 'value'))], ['id' => $apiToken->getId()]);
        $this->em()->refresh($apiToken);
    }

    public function testWritingIsNeverPossible(): void
    {
        foreach ([false, true] as $enforced) {
            $this->boot($enforced);
            [$apiToken, $token] = $this->createApiToken(ApiScope::cases(), ApiScope::cases(), variant: ApiTokenVariant::ReadOnly);

            $this->grantAllInDatabase($apiToken);

            foreach ([['PUT', '/api/hamburg/2031-01-01'], ['POST', '/api/estimate'], ['DELETE', '/api/photo/1']] as [$method, $path]) {
                self::assertSame(403, $this->api($method, $path, $token, []), $path);
                self::assertSame(401, $this->api($method, $path . '?token=' . $token, null, []), $path);
            }
        }
    }

    /** Auch wenn ein schreibender Endpunkt versehentlich nur ein Leserecht nennt. */
    public function testAWritingActionWithAReadScopeStaysClosed(): void
    {
        $controller = new class {
            #[ApiAccess(ApiScope::RideRead)]
            public function __invoke(): Response
            {
                return new Response('ausgefuehrt');
            }
        };

        foreach ([[ApiTokenVariant::ReadWrite, 'PUT', 200], [ApiTokenVariant::ReadOnly, 'PUT', 403], [ApiTokenVariant::ReadOnly, 'GET', 200]] as [$variant, $method, $status]) {
            [$apiToken] = $this->createApiToken([ApiScope::RideRead], [ApiScope::RideRead], variant: $variant);
            $request = Request::create('/api/ride', $method);
            $request->attributes->set(ApiTokenAuthenticator::REQUEST_ATTRIBUTE, $apiToken);
            $event = new ControllerEvent(static::$kernel, $controller, $request, HttpKernelInterface::MAIN_REQUEST);

            static::getContainer()->get(ApiAccessSubscriber::class)->onKernelController($event);

            self::assertSame($status, ($event->getController())()->getStatusCode(), $variant->value . ' ' . $method);
        }
    }

    public function testTheEntityOnlyReads(): void
    {
        [$apiToken] = $this->createApiToken(ApiScope::cases(), ApiScope::cases(), variant: ApiTokenVariant::ReadOnly);

        foreach (ApiScope::cases() as $scope) {
            self::assertSame(!$scope->isWrite(), \in_array($scope, $apiToken->getGrantedScopes(), true), $scope->value);
        }

        $this->grantAllInDatabase($apiToken);

        foreach (ApiScope::cases() as $scope) {
            self::assertSame(!$scope->isWrite(), $apiToken->allows($scope), $scope->value);
        }

        $this->expectException(\LogicException::class);
        $apiToken->setVariant(ApiTokenVariant::ReadWrite);
    }
}
