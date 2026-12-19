<?php declare(strict_types=1);

namespace App\EventSubscriber;

use App\Controller\Api\BaseController;
use App\Criticalmass\ApiToken\ApiAccessLogger;
use App\Entity\ApiToken;
use App\Security\ApiToken\ApiAccess;
use App\Security\ApiToken\ApiTokenAuthenticator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Prueft bei lesenden API-Zugriffen das verlangte Recht (#[ApiAccess]) und
 * protokolliert jeden Zugriff, nachdem die Antwort verschickt ist.
 *
 * Abgewiesen wird erst mit API_SCOPES_ENFORCED=1. Bis dahin steht nur im
 * Protokoll, was die Sperre treffen wuerde.
 */
final class ApiAccessSubscriber implements EventSubscriberInterface
{
    private const string MISSING_SCOPE = '_api_missing_scope';

    public function __construct(
        private readonly ApiAccessLogger $accessLogger,
        #[Autowire('%env(bool:API_SCOPES_ENFORCED)%')] private readonly bool $enforced,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::CONTROLLER => 'onKernelController',
            KernelEvents::TERMINATE => 'onKernelTerminate',
        ];
    }

    public function onKernelController(ControllerEvent $event): void
    {
        $controller = $event->getController();
        $request = $event->getRequest();

        if (!$event->isMainRequest() || !\is_array($controller) || !$controller[0] instanceof BaseController || !$request->isMethodSafe()) {
            return;
        }

        $access = $event->getAttributes(ApiAccess::class)[0] ?? null;

        if (null !== $access && null === $access->scope) {
            return;
        }

        $apiToken = $this->apiToken($request);

        if (null !== $access && null !== $apiToken && $apiToken->allows($access->scope)) {
            return;
        }

        $scope = $access->scope->value ?? 'undeclared';
        $request->attributes->set(self::MISSING_SCOPE, $scope);

        if (!$this->enforced) {
            return;
        }

        $event->setController(static fn (): JsonResponse => null === $apiToken
            ? new JsonResponse(['message' => 'API token required.', 'scope' => $scope], Response::HTTP_UNAUTHORIZED, ['WWW-Authenticate' => 'Bearer'])
            : new JsonResponse(['message' => 'Scope not granted for this API token.', 'scope' => $scope], Response::HTTP_FORBIDDEN));
    }

    public function onKernelTerminate(TerminateEvent $event): void
    {
        $request = $event->getRequest();
        $route = $request->attributes->get('_route');

        // Ohne Route ist es kein Endpunkt, sondern ein Scanner.
        if (!\is_string($route) || !str_starts_with($request->getPathInfo(), '/api/')) {
            return;
        }

        $this->accessLogger->log(
            $this->apiToken($request),
            $route,
            $request->getMethod(),
            $request->getPathInfo(),
            $event->getResponse()->getStatusCode(),
            (int) round((microtime(true) - (float) $request->server->get('REQUEST_TIME_FLOAT', microtime(true))) * 1000),
            (string) $request->getClientIp(),
            $request->attributes->get(self::MISSING_SCOPE),
        );
    }

    private function apiToken(Request $request): ?ApiToken
    {
        $apiToken = $request->attributes->get(ApiTokenAuthenticator::REQUEST_ATTRIBUTE);

        return $apiToken instanceof ApiToken ? $apiToken : null;
    }
}
