<?php declare(strict_types=1);

namespace App\EventSubscriber;

use App\Criticalmass\ApiToken\ApiTokenDailyLimit;
use App\Entity\ApiToken;
use App\Security\ApiToken\ApiTokenAuthenticator;
use App\Security\RequestPath;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Setzt die Tagesgrenze durch (ApiTokenDailyLimit), egal ob das Token als
 * Kopfzeile oder als Parameter kam.
 */
final class ApiTokenDailyLimitSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly ApiTokenDailyLimit $dailyLimit,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // Nach der Firewall (8) und den Drosseln je Token (ApiRateLimitSubscriber, 7):
        // Gezaehlt werden nur angemeldete Anfragen, die dort durchkommen.
        return [KernelEvents::REQUEST => ['onKernelRequest', 6]];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();

        // Ein CORS-Preflight ist kein Aufruf.
        if (!$event->isMainRequest() || !RequestPath::isApi($request) || $request->isMethod('OPTIONS')) {
            return;
        }

        $apiToken = $request->attributes->get(ApiTokenAuthenticator::REQUEST_ATTRIBUTE);

        if (!$apiToken instanceof ApiToken || $apiToken->isRevoked()) {
            return;
        }

        $retryAfter = $this->dailyLimit->consume($apiToken);

        if (null !== $retryAfter) {
            throw new TooManyRequestsHttpException($retryAfter, 'Daily limit of this API token exceeded.');
        }
    }
}
