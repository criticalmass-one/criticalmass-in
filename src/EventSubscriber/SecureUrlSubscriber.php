<?php declare(strict_types=1);

namespace App\EventSubscriber;

use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\RequestContext;

/**
 * Vollstaendige Adressen, die waehrend einer Anfrage entstehen (Anmeldelink, Links in
 * Mails, Rueckspruenge), tragen in Produktion immer https. Der Router uebernimmt das
 * Schema sonst aus Request::isSecure() und haengt damit an TRUSTED_PROXIES.
 */
#[When(env: 'prod')]
final readonly class SecureUrlSubscriber implements EventSubscriberInterface
{
    public function __construct(private RequestContext $requestContext)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // Jeweils gleich nach dem RouterListener (32 und 0), der den Kontext setzt.
            KernelEvents::REQUEST => ['useHttps', 31],
            KernelEvents::FINISH_REQUEST => ['useHttps', -1],
        ];
    }

    public function useHttps(): void
    {
        $this->requestContext->setScheme('https');
    }
}
