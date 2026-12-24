<?php declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\User;
use League\Bundle\OAuth2ServerBundle\Security\Authentication\Token\OAuth2Token;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Drosselt /mcp je Access-Token und je Konto. Die Grenze je Konto gilt ueber alle
 * verbundenen Apps und auch dann, wenn eine App sich staendig neue Tokens holt.
 */
final class McpRateLimitSubscriber implements EventSubscriberInterface
{
    public const array ROUTES = ['mcp_server', 'mcp_server_no_stream', 'mcp_health'];

    public function __construct(
        private readonly TokenStorageInterface $tokenStorage,
        #[Target] private readonly RateLimiterFactoryInterface $mcpTokenLimiter,
        #[Target] private readonly RateLimiterFactoryInterface $mcpAccountLimiter,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // Nach der Firewall (8), wie bei den API-Tokens: Wer kein gueltiges Token
        // hat, kommt nicht bis hierher.
        return [KernelEvents::REQUEST => ['onKernelRequest', 7]];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        // Erst die Route: Anderswo wuerde das Lesen des Tokens eine Sitzung starten.
        if (!$event->isMainRequest() || !\in_array($event->getRequest()->attributes->get('_route'), self::ROUTES, true)) {
            return;
        }

        $token = $this->tokenStorage->getToken();
        $user = $token?->getUser();

        if (!$token instanceof OAuth2Token || !$user instanceof User) {
            return;
        }

        $limit = $this->mcpTokenLimiter->create('token-' . $token->getCredentials())->consume();

        if ($limit->isAccepted()) {
            $limit = $this->mcpAccountLimiter->create('user-' . $user->getId())->consume();
        }

        if ($limit->isAccepted()) {
            return;
        }

        $event->setResponse(new JsonResponse([
            'jsonrpc' => '2.0',
            'id' => null,
            'error' => ['code' => -32000, 'message' => 'Rate limit exceeded.'],
        ], Response::HTTP_TOO_MANY_REQUESTS, [
            'Retry-After' => (string) max(1, $limit->getRetryAfter()->getTimestamp() - time()),
        ]));
    }
}
