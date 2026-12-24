<?php declare(strict_types=1);

namespace App\EventSubscriber;

use App\Security\ApiToken\ApiTokenParameter;
use App\Security\ServiceToken\ServiceToken;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Nimmt ?token=… aus Anfragen auf /api heraus, bevor sonst jemand die Adresse
 * liest, und haelt Antworten darauf aus Zwischenspeichern und Referrern heraus.
 */
final class ApiTokenParameterSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly ServiceToken $serviceToken,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // Vor allen anderen, auch vor Router (32) und ValidateRequestListener (256).
            KernelEvents::REQUEST => ['onKernelRequest', 8192],
            // Nach SecurityHeadersEventSubscriber (0) und SessionListener (-1000).
            KernelEvents::RESPONSE => ['onKernelResponse', -1100],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        ApiTokenParameter::cleanReferer($request);

        // Weiter gefasst als RequestPath::isApi(): /api, //api/… und /API/… sind
        // keine Endpunkte, der Router leitet sie aber samt Abfrage um.
        if (1 !== preg_match('#^[/\\\\.]+api(/|$)#Di', rawurldecode($request->getPathInfo()))) {
            return;
        }

        ApiTokenParameter::extractFrom($request);

        // Die Kopfzeile geht vor, auch die der eigenen Dienste.
        if ($this->serviceToken->istGueltig($request)) {
            ApiTokenParameter::ignore($request);
        }
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest() || !ApiTokenParameter::wasSent($event->getRequest())) {
            return;
        }

        $headers = $event->getResponse()->headers;
        $headers->set('Cache-Control', 'private, no-store');
        $headers->remove('Expires');
        $headers->set('Referrer-Policy', 'no-referrer');
    }
}
