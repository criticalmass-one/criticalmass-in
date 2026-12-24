<?php declare(strict_types=1);

namespace App\EventSubscriber;

use App\Security\ContentSecurityPolicy;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

class SecurityHeadersEventSubscriber implements EventSubscriberInterface
{
    /**
     * Request-Attribut fuer Seiten, deren Formular per Weiterleitung auf einer
     * anderen Seite enden kann (Zustimmung fuer verbundene Apps, Anmeldung davor).
     */
    public const string FORM_LEADS_TO_OTHER_SITE = '_form_leads_to_other_site';

    public function __construct(private readonly ContentSecurityPolicy $contentSecurityPolicy)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::RESPONSE => 'onResponse',
        ];
    }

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
            $response->headers->set($this->contentSecurityPolicy->headerName(), $this->contentSecurityPolicy->headerValue(
                $embeddable,
                $event->getRequest()->attributes->getBoolean(self::FORM_LEADS_TO_OTHER_SITE),
            ));
        }

        // HSTS nur über HTTPS senden (Browser ignorieren es sonst ohnehin).
        if ($event->getRequest()->isSecure() && !$response->headers->has('Strict-Transport-Security')) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }
    }
}
