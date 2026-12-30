<?php declare(strict_types=1);

namespace App\EventSubscriber;

use App\Criticalmass\RateLimit\ClientNetwork;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Drosselt die Textsuchen der Webseite je Client-Netz: Jede liest ganze Tabellen.
 */
final class SearchRateLimitSubscriber implements EventSubscriberInterface
{
    public const array ROUTES = [
        'caldera_criticalmass_board_search',
        'caldera_criticalmass_search_query',
    ];

    public function __construct(
        #[Target] private readonly RateLimiterFactoryInterface $siteSearchLimiter,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // Nach dem Router (32), der die Route bestimmt.
        return [KernelEvents::REQUEST => ['onKernelRequest', 16]];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();

        if (!$event->isMainRequest() || !\in_array($request->attributes->get('_route'), self::ROUTES, true)) {
            return;
        }

        $limit = $this->siteSearchLimiter->create(ClientNetwork::of($request))->consume();

        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()), 'Too many searches.');
        }
    }
}
