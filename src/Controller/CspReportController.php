<?php declare(strict_types=1);

namespace App\Controller;

use App\Security\ContentSecurityPolicy;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingExceptionInterface;
use Symfony\Component\Routing\RouterInterface;

/**
 * Nimmt die Meldungen der Browser ueber Verstoesse gegen die
 * Content-Security-Policy an und schreibt sie ins Log.
 *
 * Festgehalten wird nur, was zur Auswertung noetig ist: Regel, Herkunft der
 * blockierten Quelle, Name der Route und Skriptdatei. Vollstaendige Adressen
 * (sie koennen Schluessel enthalten), IP-Adresse und Browserkennung nicht.
 */
final class CspReportController
{
    private const int MAX_LENGTH = 16384;

    public function __construct(
        private readonly RouterInterface $router,
        #[Autowire(service: 'monolog.logger.csp')]
        private readonly LoggerInterface $logger,
        #[Autowire(service: 'limiter.csp_report')]
        private readonly RateLimiterFactoryInterface $limiter,
    ) {
    }

    #[Route(ContentSecurityPolicy::REPORT_PATH, name: 'caldera_criticalmass_csp_report', methods: ['POST'], priority: 500)]
    public function __invoke(Request $request): Response
    {
        $report = $this->readReport($request);

        if (null !== $report && $this->limiter->create('global')->consume()->isAccepted()) {
            $this->logger->info('CSP violation', $report);
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * @return array<string, string|int|null>|null
     */
    private function readReport(Request $request): ?array
    {
        if ((int) $request->headers->get('Content-Length', '0') > self::MAX_LENGTH) {
            return null;
        }

        $content = $request->getContent();

        if (\strlen($content) > self::MAX_LENGTH) {
            return null;
        }

        $data = json_decode($content, true, 8);
        $report = \is_array($data) ? $data['csp-report'] ?? null : null;

        if (!\is_array($report)) {
            return null;
        }

        $text = static fn (string $key): string => \is_string($report[$key] ?? null) ? $report[$key] : '';

        $directive = strtok($text('effective-directive') ?: $text('violated-directive'), ' ');
        $blocked = $this->describeSource($text('blocked-uri'));

        $script = $this->describeScript($text('source-file'));

        // Ohne gueltige Regel ist es keine Meldung, und Erweiterungen des
        // Browsers gehoeren nicht zur Seite.
        if (false === $directive || 1 !== preg_match('/^[a-z-]{1,40}$/D', $directive)
            || str_ends_with($blocked, '-extension') || str_ends_with($script, '-extension')) {
            return null;
        }

        return [
            'directive' => $directive,
            'blocked' => $blocked,
            'route' => $this->routeName($text('document-uri')),
            'script' => $script,
            'line' => \is_int($report['line-number'] ?? null) ? $report['line-number'] : null,
            'enforced' => 'enforce' === $text('disposition') ? 1 : 0,
        ];
    }

    /**
     * Nur Schema und Host bzw. das Schluesselwort (inline, eval, data).
     */
    private function describeSource(string $source): string
    {
        if (1 === preg_match('~^(https?|wss?)://[a-z0-9.-]{1,100}(?::\d{1,5})?(?=[/?#]|$)~i', $source, $matches)) {
            return $matches[0];
        }

        return 1 === preg_match('~^[a-z][a-z-]{0,30}(?=:|$)~i', $source, $matches) ? $matches[0] : '';
    }

    /**
     * Skriptdateien mit Namen, alles andere (die Seite selbst) nur mit Host.
     */
    private function describeScript(string $source): string
    {
        return $this->describeSource($source)
            . (1 === preg_match('~^https?://[^/?#]+(?:/[\w.-]{1,60}){0,5}(/[\w.-]{1,100}\.m?js)(?=[?#]|$)~i', $source, $matches) ? $matches[1] : '');
    }

    private function routeName(string $uri): ?string
    {
        $path = parse_url($uri, PHP_URL_PATH);

        if (!\is_string($path) || !str_starts_with($path, '/')) {
            return null;
        }

        $context = $this->router->getContext();

        try {
            $this->router->setContext((clone $context)->setMethod('GET'));
            $route = $this->router->match($path)['_route'] ?? null;

            return \is_string($route) ? $route : null;
        } catch (RoutingExceptionInterface) {
            return null;
        } finally {
            $this->router->setContext($context);
        }
    }
}
