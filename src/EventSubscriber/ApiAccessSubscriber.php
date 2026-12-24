<?php declare(strict_types=1);

namespace App\EventSubscriber;

use App\Controller\Api\BaseController;
use App\Criticalmass\ApiToken\ApiAccessLogger;
use App\Entity\ApiToken;
use App\Security\ApiToken\ApiAccess;
use App\Security\ApiToken\ApiGrant;
use App\Security\ApiToken\ApiTokenAuthenticator;
use App\Security\ApiToken\ApiTokenVariant;
use App\Security\ApiToken\PublicRideQuery;
use App\Security\RequestPath;
use App\Security\ServiceToken\ServiceToken;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Prueft bei API-Zugriffen das verlangte Recht (#[ApiAccess]) und
 * protokolliert jeden Zugriff, nachdem die Antwort verschickt ist.
 *
 * Schreiben mit einem API-Token verlangt das Recht immer. Lesen wird erst mit
 * API_SCOPES_ENFORCED=1 abgewiesen; bis dahin steht nur im Protokoll, was die
 * Sperre treffen wuerde. Ohne Token frei bleibt dann nur PublicRideQuery; eine
 * Anmeldung im Browser ersetzt kein Token.
 */
final class ApiAccessSubscriber implements EventSubscriberInterface
{
    private const string MISSING_SCOPE = '_api_missing_scope';

    public function __construct(
        private readonly ApiAccessLogger $accessLogger,
        private readonly ServiceToken $serviceToken,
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
        $request = $event->getRequest();

        if (!$event->isMainRequest()) {
            return;
        }

        $apiToken = $this->apiToken($request);
        $access = $event->getAttributes(ApiAccess::class)[0] ?? null;
        $write = !$request->isMethodSafe();

        if ($write) {
            // Ohne API-Token schreibt nur ein eigener Dienst; das regelt die access_control.
            if (null === $apiToken) {
                return;
            }
        } else {
            $controller = $event->getController();

            // Auch was unter /api ohne BaseController liegt, ist gesperrt. OPTIONS liest nichts.
            if ($request->isMethod('OPTIONS') || (!RequestPath::isApi($request) && !(\is_array($controller) && $controller[0] instanceof BaseController))) {
                return;
            }

            // Die eigenen Dienste lesen alles mit ihrem Dienst-Token.
            if ($this->serviceToken->istGueltig($request)) {
                ApiGrant::grant($request);

                return;
            }
        }

        $scope = $access?->scope;
        // Gilt auch dann, wenn ein schreibender Endpunkt versehentlich nur ein Leserecht nennt.
        $readOnly = ApiTokenVariant::ReadOnly === $apiToken?->getVariant();

        if (null !== $scope && !($write && $readOnly) && !$access->serviceOnly && null !== $apiToken && $apiToken->allows($scope)) {
            ApiGrant::grant($request);

            return;
        }

        if (!$write && PublicRideQuery::matches($request)) {
            return;
        }

        $missing = true === $access?->serviceOnly ? 'service' : ($scope->value ?? 'undeclared');
        $request->attributes->set(self::MISSING_SCOPE, $missing);

        // Schreiben verlangt das Recht immer, Lesen erst mit eingeschalteter Sperre.
        if (!$write && !$this->enforced) {
            return;
        }

        $event->setController(static fn (): JsonResponse => null === $apiToken
            ? new JsonResponse(['message' => 'API token required.', 'scope' => $missing], Response::HTTP_UNAUTHORIZED, ['WWW-Authenticate' => 'Bearer'])
            : new JsonResponse(['message' => 'Scope not granted for this API token.', 'scope' => $missing], Response::HTTP_FORBIDDEN));
    }

    public function onKernelTerminate(TerminateEvent $event): void
    {
        $request = $event->getRequest();
        $route = $request->attributes->get('_route');

        // Ohne Route ist es kein Endpunkt, sondern ein Scanner.
        if (!\is_string($route) || !RequestPath::isApi($request)) {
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
