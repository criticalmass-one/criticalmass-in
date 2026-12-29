<?php declare(strict_types=1);

namespace Tests\Command\Cycles;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class GenerateRidesCommandTest extends KernelTestCase
{
    public static function setUpBeforeClass(): void
    {
        // Baut den Container bei leerem Cache vorab auf; danach laesst sich http_client ersetzen.
        self::bootKernel();
        self::ensureKernelShutdown();
    }

    protected function tearDown(): void
    {
        unset($_ENV['CRITICALMASS_RIDE_GENERATOR_TOKEN'], $_SERVER['CRITICALMASS_RIDE_GENERATOR_TOKEN']);

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function generatorTokenProvider(): iterable
    {
        yield 'kein Token' => ['', []];
        yield 'Token gesetzt' => ['generator-token', ['X-API-Token: generator-token']];
    }

    /**
     * @param list<string> $expectedHeaders
     */
    #[DataProvider('generatorTokenProvider')]
    public function testSendsTheGeneratorTokenOnlyWhenConfigured(string $token, array $expectedHeaders): void
    {
        $_ENV['CRITICALMASS_RIDE_GENERATOR_TOKEN'] = $_SERVER['CRITICALMASS_RIDE_GENERATOR_TOKEN'] = $token;

        $kernel = self::bootKernel();

        $requests = [];
        self::getContainer()->set('http_client', new MockHttpClient(
            static function (string $method, string $url, array $options) use (&$requests): MockResponse {
                $requests[] = [$method, $url, $options['headers']];

                return new MockResponse('[]');
            }
        ));

        $tester = new CommandTester((new Application($kernel))->find('criticalmass:cycles:generate-rides'));
        $month = (new \DateTimeImmutable('first day of next month'))->format('Y-m');
        $tester->execute(['--from' => $month, '--until' => $month, '--city' => 'hamburg', '--dry-run' => true]);

        $tester->assertCommandIsSuccessful();
        self::assertCount(1, $requests);

        [$method, $url, $headers] = $requests[0];
        self::assertSame('POST', $method);
        self::assertStringEndsWith('/api/preview', $url);
        self::assertContains('Content-Type: application/json', $headers);
        self::assertSame($expectedHeaders, array_values(preg_grep('/^X-API-Token:/i', $headers)));
    }
}
