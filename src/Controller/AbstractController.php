<?php declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController as AbstractFrameworkController;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

abstract class AbstractController extends AbstractFrameworkController
{
    public function __construct(
        protected readonly ManagerRegistry $managerRegistry
    )
    {

    }

    /**
     * Zieht einen Token je angemeldetem Nutzer ab; ist der Eimer leer, gibt es eine 429.
     *
     * @throws TooManyRequestsHttpException
     */
    protected function throttle(RateLimiterFactoryInterface $limiter): void
    {
        $user = $this->getUser();
        $key = $user instanceof User ? 'user-' . $user->getId() : 'user-' . $user?->getUserIdentifier();
        $limit = $limiter->create($key)->consume();

        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()), 'Zu viele Änderungen in kurzer Zeit. Bitte warte einen Moment.');
        }
    }
}
