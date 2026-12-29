<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Controller\CspReportController;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Routing\RouterInterface;

final class CspReportControllerTest extends KernelTestCase
{
    /** @var list<array<mixed>> */
    private array $entries = [];

    private function controller(int $limit = 10): CspReportController
    {
        $logger = $this->createMock(AbstractLogger::class);
        $logger->method('info')->willReturnCallback(function (string|\Stringable $message, array $context): void {
            $this->entries[] = $context;
        });

        return new CspReportController(
            self::getContainer()->get(RouterInterface::class),
            $logger,
            new RateLimiterFactory(['id' => 'csp_report', 'policy' => 'fixed_window', 'limit' => $limit, 'interval' => '1 hour'], new InMemoryStorage()),
        );
    }

    /** @param array<string, mixed> $report */
    private function send(CspReportController $controller, array $report): int
    {
        $request = Request::create('/csp-report', 'POST', server: ['CONTENT_TYPE' => 'application/csp-report'], content: (string) json_encode(['csp-report' => $report]));

        return $controller($request)->getStatusCode();
    }

    public function testAReportIsLoggedWithoutFullAddresses(): void
    {
        $status = $this->send($this->controller(), [
            'document-uri' => 'https://criticalmass.in/login?token=geheim',
            'referrer' => 'https://criticalmass.in/profile/',
            'effective-directive' => 'script-src-elem',
            'blocked-uri' => 'https://example.org/lib/file.js?key=geheim',
            'source-file' => 'https://criticalmass.in/build/app.js?v=geheim',
            'line-number' => 12,
            'disposition' => 'report',
        ]);

        self::assertSame(204, $status);
        self::assertSame([[
            'directive' => 'script-src-elem',
            'blocked' => 'https://example.org',
            'route' => 'login',
            'script' => 'https://criticalmass.in/app.js',
            'line' => 12,
            'enforced' => 0,
        ]], $this->entries);
    }

    public function testThePageItselfIsNamedByItsRouteOnly(): void
    {
        $this->send($this->controller(), [
            'document-uri' => 'https://criticalmass.in/hamburg/geheim-js',
            'violated-directive' => 'style-src-attr \'self\'',
            'blocked-uri' => 'inline',
            'source-file' => 'https://criticalmass.in/hamburg/geheim-js',
            'disposition' => 'enforce',
        ]);

        self::assertCount(1, $this->entries);
        self::assertSame('style-src-attr', $this->entries[0]['directive']);
        self::assertSame('inline', $this->entries[0]['blocked']);
        self::assertSame('https://criticalmass.in', $this->entries[0]['script']);
        self::assertSame(1, $this->entries[0]['enforced']);
        self::assertStringNotContainsString('geheim', (string) json_encode($this->entries));
    }

    /** @return iterable<string, array{string}> */
    public static function unusableBodies(): iterable
    {
        yield 'leer' => [''];
        yield 'kein JSON' => ['csp'];
        yield 'andere Form' => ['[1, 2]'];
        yield 'ohne Regel' => ['{"csp-report": {"blocked-uri": "inline"}}'];
        yield 'falsche Typen' => ['{"csp-report": {"effective-directive": ["a"], "blocked-uri": {}}}'];
        yield 'mehrzeilige Regel' => ['{"csp-report": {"effective-directive": "script-src\nx"}}'];
        yield 'Browser-Erweiterung' => ['{"csp-report": {"effective-directive": "script-src", "blocked-uri": "chrome-extension://abc/x.js"}}'];
        yield 'zu lang' => ['{"csp-report": {"effective-directive": "script-src", "script-sample": "' . str_repeat('a', 20000) . '"}}'];
    }

    #[DataProvider('unusableBodies')]
    public function testUnusableReportsAreIgnored(string $body): void
    {
        $response = $this->controller()(Request::create('/csp-report', 'POST', content: $body));

        self::assertSame(204, $response->getStatusCode());
        self::assertSame([], $this->entries);
    }

    public function testReportsBeyondTheLimitAreDropped(): void
    {
        $controller = $this->controller(2);

        for ($i = 0; $i < 4; ++$i) {
            self::assertSame(204, $this->send($controller, ['effective-directive' => 'img-src', 'blocked-uri' => 'data']));
        }

        self::assertCount(2, $this->entries);
        self::assertNull($this->entries[0]['route']);
    }

    public function testTheRouterKeepsItsContext(): void
    {
        $router = self::getContainer()->get(RouterInterface::class);
        $context = $router->getContext();

        $this->send($this->controller(), ['effective-directive' => 'img-src', 'document-uri' => 'https://criticalmass.in/kein/solcher/pfad/hier']);

        self::assertSame($context, $router->getContext());
        self::assertCount(1, $this->entries);
    }
}
