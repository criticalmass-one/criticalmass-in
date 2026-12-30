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
 * Drosselt die Datenadressen der Karten je Client-Netz. Sie liegen ausserhalb
 * von /api und brauchen kein Token, sollen es aber auch nicht ersetzen.
 */
final class MapDataRateLimitSubscriber implements EventSubscriberInterface
{
    public const array ROUTES = [
        'caldera_criticalmass_ride_map_rides',
        'caldera_criticalmass_explore_map_data',
        'caldera_criticalmass_region_map_data',
        'caldera_criticalmass_promotion_map_data',
        'caldera_criticalmass_ride_map_data',
        'caldera_criticalmass_city_route_overlay_data',
    ];

    public function __construct(
        #[Target] private readonly RateLimiterFactoryInterface $mapDataLimiter,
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

        $limit = $this->mapDataLimiter->create(ClientNetwork::of($request))->consume();

        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(max(0, $limit->getRetryAfter()->getTimestamp() - time()), 'Too many map requests.');
        }
    }
}
