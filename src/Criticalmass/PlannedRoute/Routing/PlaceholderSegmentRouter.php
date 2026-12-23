<?php declare(strict_types=1);

namespace App\Criticalmass\PlannedRoute\Routing;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Platzhalter, bis es den Routing-Dienst gibt: Er rechnet nichts. Der Endpunkt antwortet
 * damit immer „nicht verfügbar“, und der Editor zeichnet gerade Linien.
 *
 * `ROUTING_URL` wird hier schon gelesen, damit der spätere Client nur diese Klasse ablöst.
 */
final readonly class PlaceholderSegmentRouter implements SegmentRouterInterface
{
    public function __construct(
        #[Autowire(env: 'ROUTING_URL')]
        private string $routingUrl,
    ) {
    }

    public function isAvailable(): bool
    {
        return '' !== trim($this->routingUrl);
    }

    public function route(string $profile, array $segments): array
    {
        throw new SegmentRoutingException('Kein Routing-Dienst.');
    }
}
