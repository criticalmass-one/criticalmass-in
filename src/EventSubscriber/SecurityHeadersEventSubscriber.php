<?php declare(strict_types=1);

namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

class SecurityHeadersEventSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::RESPONSE => 'onResponse',
        ];
    }

    /**
     * Content-Security-Policy zunächst nur als Report-Only ausrollen: bricht
     * nichts, sammelt aber Verstöße (z. B. Inline-Skripte), bevor auf eine
     * erzwingende Policy umgestellt wird. `script-src` bewusst ohne
     * `unsafe-inline`, damit Inline-Skripte sichtbar werden.
     * matomo.caldera.cc ist unser selbst gehostetes Matomo (Tracker-Loader
     * matomo.js und das Opt-Out-Widget auf den Datenschutzseiten).
     * captcha.maltehuebner.dev liefert das Captcha-Widget; es rechnet in einem
     * Web Worker, den es aus einer blob:-URL startet (worker-src).
     */
    private const CONTENT_SECURITY_POLICY = "default-src 'self'; "
        . "base-uri 'self'; "
        . "object-src 'none'; "
        . "frame-ancestors 'self'; "
        . "img-src 'self' data: https:; "
        . "font-src 'self' data: https:; "
        . "style-src 'self' 'unsafe-inline'; "
        . "script-src 'self' https://matomo.caldera.cc https://captcha.maltehuebner.dev; "
        . "worker-src 'self' blob:; "
        . "connect-src 'self' https:";

    public function onResponse(ResponseEvent $event): void
    {
        $response = $event->getResponse();
        // Routen mit `_embeddable` (Stadt-Widget) dürfen in fremde Seiten eingebettet werden.
        $embeddable = $event->getRequest()->attributes->getBoolean('_embeddable');

        if ($embeddable) {
            $response->headers->remove('X-Frame-Options');
        } else {
            $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        }

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(self)');

        if (!$response->headers->has('Content-Security-Policy-Report-Only')
            && !$response->headers->has('Content-Security-Policy')) {
            $response->headers->set('Content-Security-Policy-Report-Only', $embeddable
                ? str_replace("frame-ancestors 'self'", 'frame-ancestors *', self::CONTENT_SECURITY_POLICY)
                : self::CONTENT_SECURITY_POLICY);
        }

        // HSTS nur über HTTPS senden (Browser ignorieren es sonst ohnehin).
        if ($event->getRequest()->isSecure() && !$response->headers->has('Strict-Transport-Security')) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }
    }
}
