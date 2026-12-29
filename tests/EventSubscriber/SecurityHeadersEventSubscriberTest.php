<?php declare(strict_types=1);

namespace Tests\EventSubscriber;

use App\EventSubscriber\SecurityHeadersEventSubscriber;
use App\Security\ContentSecurityPolicy;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class SecurityHeadersEventSubscriberTest extends TestCase
{
    private function dispatch(Request $request, ?Response $response = null, bool $enforced = false): Response
    {
        $response ??= new Response();

        $event = new ResponseEvent(
            $this->createMock(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            $response,
        );

        (new SecurityHeadersEventSubscriber(new ContentSecurityPolicy($enforced, 'https://captcha.example', 'https://maps.example')))->onResponse($event);

        return $response;
    }

    public function testSetsBaselineAndReportOnlyCsp(): void
    {
        $response = $this->dispatch(Request::create('http://example.org/'));

        self::assertSame('SAMEORIGIN', $response->headers->get('X-Frame-Options'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertStringContainsString("default-src 'self'", (string) $response->headers->get('Content-Security-Policy-Report-Only'));
        self::assertStringContainsString("object-src 'none'", (string) $response->headers->get('Content-Security-Policy-Report-Only'));
    }

    public function testCspIsEnforcedWhenSwitchedOn(): void
    {
        $response = $this->dispatch(Request::create('http://example.org/'), enforced: true);

        self::assertStringContainsString("script-src 'self';", (string) $response->headers->get('Content-Security-Policy'));
        self::assertFalse($response->headers->has('Content-Security-Policy-Report-Only'));
    }

    public function testOnlyMarkedPagesMaySendFormsOnToOtherSites(): void
    {
        $request = Request::create('http://example.org/');
        $header = 'Content-Security-Policy-Report-Only';

        self::assertStringContainsString("form-action 'self';", (string) $this->dispatch($request)->headers->get($header));

        $request->attributes->set(SecurityHeadersEventSubscriber::FORM_LEADS_TO_OTHER_SITE, true);

        self::assertStringContainsString("form-action 'self' https: http:;", (string) $this->dispatch($request)->headers->get($header));
    }

    public function testHstsOnlyOnSecureRequest(): void
    {
        $insecure = $this->dispatch(Request::create('http://example.org/'));
        self::assertFalse($insecure->headers->has('Strict-Transport-Security'));

        $secure = $this->dispatch(Request::create('https://example.org/'));
        self::assertStringContainsString('max-age=', (string) $secure->headers->get('Strict-Transport-Security'));
        self::assertStringContainsString('includeSubDomains', (string) $secure->headers->get('Strict-Transport-Security'));
    }

    public function testDoesNotOverrideExistingEnforcingCsp(): void
    {
        $response = new Response();
        $response->headers->set('Content-Security-Policy', "default-src 'none'");

        $result = $this->dispatch(Request::create('http://example.org/'), $response);

        self::assertFalse($result->headers->has('Content-Security-Policy-Report-Only'));
        self::assertSame("default-src 'none'", $result->headers->get('Content-Security-Policy'));
    }
}
