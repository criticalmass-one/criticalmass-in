<?php declare(strict_types=1);

namespace Tests\Security;

use App\Design\DesignChoice;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;
use Tests\Controller\V2\AbstractV2TestCase;

/**
 * Seiten mit CSP_ENFORCE=1 im fertigen HTML pruefen: Was Formulare, Erweiterungen und
 * Attribute erzeugen, sieht der Vorlagentest (ContentSecurityPolicyTest) nicht.
 */
final class EnforcedContentSecurityPolicyTest extends AbstractV2TestCase
{
    private mixed $enforceBefore;

    protected function setUp(): void
    {
        $this->enforceBefore = $_ENV['CSP_ENFORCE'] ?? null;
        $_ENV['CSP_ENFORCE'] = '1';

        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        if (null === $this->enforceBefore) {
            unset($_ENV['CSP_ENFORCE']);
        } else {
            $_ENV['CSP_ENFORCE'] = $this->enforceBefore;
        }
    }

    /** @return iterable<string, array{string, ?string, string}> */
    public static function pages(): iterable
    {
        $pages = [
            [null, ['/', '/login', '/calendar', '/map', '/citylist', '/hamburg', '/hamburg/einbinden', '/hamburg/widget', '/search/query?query=hamburg', '/content/privacy', '/statistic', '/diese-seite-gibt-es-nicht']],
            [self::USER, ['/upload', '/hamburg/edit', '/hamburg/add-ride', '/track/list', '/profile/', '/profile/passkeys', '/profile/heatmap']],
            [self::ADMIN, ['/moderation/fotos', '/moderation/reports', '/moderation/api-tokens', '/hamburg/cycles/list']],
        ];

        foreach ([DesignChoice::V1, DesignChoice::V2] as $design) {
            foreach ($pages as [$email, $urls]) {
                foreach ($urls as $url) {
                    yield $design . ' ' . $url => [$design, $email, $url];
                }
            }
        }
    }

    #[DataProvider('pages')]
    public function testThePageWorksUnderTheEnforcedPolicy(string $design, ?string $email, string $url): void
    {
        if (null !== $email) {
            $this->loginAs($this->client, $email);
        }

        $this->useDesign($design);
        $crawler = $this->client->request('GET', $url);
        $response = $this->client->getResponse();

        self::assertContains($response->getStatusCode(), [Response::HTTP_OK, Response::HTTP_NOT_FOUND]);
        self::assertStringContainsString("script-src 'self';", (string) $response->headers->get('Content-Security-Policy'));
        self::assertFalse($response->headers->has('Content-Security-Policy-Report-Only'));

        self::assertSame([], $this->inlineScripts($crawler), 'Inline-Skript');
        self::assertSame([], $this->handlers($crawler), 'Handler im Attribut');
        self::assertSame([], $this->foreign($crawler, 'script[src]', 'src'), 'Skript eines fremden Hosts');
        self::assertSame([], $this->foreign($crawler, 'link[rel~="stylesheet"]', 'href'), 'Stylesheet eines fremden Hosts');
        self::assertSame([], $this->foreign($crawler, 'iframe[src]', 'src'), 'fremder Rahmen');
        self::assertSame([], $this->foreign($crawler, 'form[action]', 'action'), 'Formular an einen fremden Host');
        self::assertSame([], $this->foreign($crawler, 'button[formaction], input[formaction]', 'formaction'), 'Formular an einen fremden Host');
    }

    /** Fuer den Rueckweg reicht der Schalter: Der Container liest ihn bei jedem Request. */
    public function testTheSwitchIsReadAtRuntime(): void
    {
        $this->client->enableReboot();

        $this->client->request('GET', '/login');
        self::assertResponseHasHeader('Content-Security-Policy');

        $_ENV['CSP_ENFORCE'] = '0';
        $this->client->request('GET', '/login');
        self::assertResponseNotHasHeader('Content-Security-Policy');
        self::assertResponseHasHeader('Content-Security-Policy-Report-Only');
    }

    /** Ausgeliefert wird die Regel nur meldend; eingeschaltet wird sie je Installation. */
    public function testTheDefaultOnlyReports(): void
    {
        $root = \dirname(__DIR__, 2);

        self::assertStringContainsString("env(CSP_ENFORCE): '0'", (string) file_get_contents($root . '/config/services.yaml'));
        self::assertMatchesRegularExpression('/^CSP_ENFORCE=0$/m', (string) file_get_contents($root . '/.env.dist'));
    }

    /** @return list<string> */
    private function inlineScripts(Crawler $crawler): array
    {
        // Datenbloecke (JSON) fuehrt der Browser nicht aus.
        return $crawler->filterXPath('//script[not(@src)][not(contains(@type, "json"))]')
            ->each(static fn (Crawler $script): string => $script->outerHtml());
    }

    /** @return list<string> */
    private function handlers(Crawler $crawler): array
    {
        return $crawler->filterXPath('//*[@*[starts-with(name(), "on") or starts-with(normalize-space(.), "javascript:")]]')
            ->each(static fn (Crawler $node): string => mb_substr($node->outerHtml(), 0, 200));
    }

    /** @return list<string> */
    private function foreign(Crawler $crawler, string $selector, string $attribute): array
    {
        $urls = $crawler->filter($selector)->each(static fn (Crawler $node): string => (string) $node->attr($attribute));

        return array_values(array_filter(
            $urls,
            static fn (string $url): bool => 1 === preg_match('~^(?:[a-z][a-z0-9+.-]*:)?//(?!localhost(?:[:/]|$))|^(?:data|blob):~i', $url),
        ));
    }
}
