<?php declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController as AbstractFrameworkController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

abstract class AbstractController extends AbstractFrameworkController
{
    public function __construct(
        protected readonly ManagerRegistry $managerRegistry
    )
    {

    }

    protected const string MESSAGE_THROTTLED = 'Zu viele Änderungen in kurzer Zeit. Bitte warte einen Moment.';

    /**
     * Zieht einen Token je angemeldetem Nutzer ab; ist der Eimer leer, gibt es eine 429.
     *
     * @throws TooManyRequestsHttpException
     */
    protected function throttle(RateLimiterFactoryInterface $limiter): void
    {
        $retryAfter = $this->secondsUntilAccepted($limiter);

        if (null !== $retryAfter) {
            throw new TooManyRequestsHttpException($retryAfter, self::MESSAGE_THROTTLED);
        }
    }

    /**
     * Zieht einen Token je angemeldetem Nutzer ab. Ist der Eimer leer, kommen die Sekunden
     * bis zum nächsten Versuch zurück, sonst null. Für Seiten, die eine Absage selbst
     * zeigen wollen, statt die Fehlerseite an die Stelle der Arbeit des Nutzers zu setzen.
     */
    protected function secondsUntilAccepted(RateLimiterFactoryInterface $limiter): ?int
    {
        $user = $this->getUser();
        $key = $user instanceof User ? 'user-' . $user->getId() : 'user-' . $user?->getUserIdentifier();
        $limit = $limiter->create($key)->consume();

        return $limit->isAccepted() ? null : max(1, $limit->getRetryAfter()->getTimestamp() - time());
    }

    /**
     * Für Seiten mit privaten Daten: Weder ein Zwischenspeicher noch der Browser hebt die
     * Antwort auf.
     */
    protected function keepPrivate(Response $response): Response
    {
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
