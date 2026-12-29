<?php declare(strict_types=1);

namespace App\EventSubscriber;

use App\Security\RequestPath;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * Ohne diesen Subscriber beantwortet die Firewall `main` einen anonymen
 * Schreibzugriff auf /api mit einer Umleitung auf /login. Ein Dienst, der
 * Umleitungen folgt (der weather-fetcher erlaubt 20), bekommt dann eine
 * HTML-Seite mit Status 200 und haelt das womoeglich fuer Erfolg. Deshalb
 * gibt es hier ein klares 401 als JSON.
 *
 * Laeuft vor dem ExceptionListener der Firewall (Prioritaet 1).
 */
final class ApiAuthenticationRequiredSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly TokenStorageInterface $tokenStorage,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::EXCEPTION => ['onKernelException', 2],
        ];
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        if (!RequestPath::isApi($event->getRequest())) {
            return;
        }

        $exception = $event->getThrowable();

        if (!$exception instanceof AccessDeniedException && !$exception instanceof AuthenticationException) {
            return;
        }

        if (null !== $this->tokenStorage->getToken()?->getUser()) {
            return;
        }

        $event->setResponse(new JsonResponse(
            ['message' => 'Authentication required: log in or send a valid X-Criticalmass-Token.'],
            Response::HTTP_UNAUTHORIZED,
        ));
    }
}
