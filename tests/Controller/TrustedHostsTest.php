<?php declare(strict_types=1);

namespace Tests\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Yaml\Yaml;

final class TrustedHostsTest extends WebTestCase
{
    private const string PATH = '/login';

    /** @var array{array<mixed>, array<mixed>} */
    private array $environment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->environment = [$_ENV, $_SERVER];
    }

    protected function tearDown(): void
    {
        [$_ENV, $_SERVER] = $this->environment;

        parent::tearDown();

        // Beides haelt Request statisch, ueber den Kernel hinaus.
        Request::setTrustedHosts([]);
        Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
    }

    private function useProductionHosts(): void
    {
        $config = Yaml::parseFile(\dirname(__DIR__, 2) . '/config/packages/framework.yaml');

        $_ENV['TRUSTED_HOSTS'] = $_SERVER['TRUSTED_HOSTS'] = $config['parameters']['env(TRUSTED_HOSTS)'];
    }

    /** @return iterable<string, array{string, int}> */
    public static function hosts(): iterable
    {
        yield 'criticalmass.in' => ['criticalmass.in', 200];
        yield 'www' => ['www.criticalmass.in', 200];
        yield 'criticalmass.one' => ['criticalmass.one', 200];
        yield 'mit Port' => ['criticalmass.in:443', 200];
        yield 'anderer Name' => ['example.org', 400];
        yield 'laengerer Name' => ['criticalmass.in.example.org', 400];
        yield 'anderer Anfang' => ['xcriticalmass.in', 400];
    }

    #[DataProvider('hosts')]
    public function testOnlyListedHostsAreServed(string $host, int $status): void
    {
        $this->useProductionHosts();

        $client = static::createClient();
        $client->request('GET', self::PATH, server: ['HTTP_HOST' => $host]);

        self::assertResponseStatusCodeSame($status);
    }

    public function testAnyHostIsServedWithoutAList(): void
    {
        $client = static::createClient();
        $client->request('GET', self::PATH, server: ['HTTP_HOST' => 'localhost:8000']);

        self::assertResponseIsSuccessful();
    }

    public function testTheHostComesFromTheHostHeader(): void
    {
        $_ENV['TRUSTED_PROXIES'] = $_SERVER['TRUSTED_PROXIES'] = '127.0.0.1';

        $client = static::createClient();
        $client->request('GET', self::PATH, server: [
            'HTTP_HOST' => 'criticalmass.in',
            'HTTP_X_FORWARDED_HOST' => 'example.org',
            'HTTP_X_FORWARDED_PORT' => '8443',
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_FOR' => '192.0.2.7',
        ]);

        self::assertSame('https://criticalmass.in', $client->getRequest()->getSchemeAndHttpHost());
        self::assertSame('192.0.2.7', $client->getRequest()->getClientIp());
    }
}
