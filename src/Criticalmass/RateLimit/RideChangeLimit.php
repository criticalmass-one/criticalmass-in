<?php declare(strict_types=1);

namespace App\Criticalmass\RateLimit;

use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Tagesgrenze je Konto fuer Aenderungen an Touren: bearbeiten, Vorschaubild, absagen und
 * wieder einschalten, auf der Webseite und mit API-Token aus demselben Eimer.
 *
 * Administratoren und eigene Dienste sind ausgenommen, wie bei {@see CreationLimit}.
 */
class RideChangeLimit
{
    public const string MESSAGE = 'Du hast heute schon sehr viele Touren geändert. Bitte versuche es später noch einmal.';

    public function __construct(
        private readonly Security $security,
        #[Target] private readonly RateLimiterFactoryInterface $rideChangeLimiter,
    ) {
    }

    /**
     * Nach isValid() aufrufen. Bei einer Absage steht der Grund am Formular, die
     * Eingaben bleiben stehen.
     */
    public function accept(FormInterface $form): bool
    {
        if ($this->isAccepted()) {
            return true;
        }

        $form->addError(new FormError(self::MESSAGE));

        return false;
    }

    public function isAccepted(): bool
    {
        return $this->consume()?->isAccepted() ?? true;
    }

    /**
     * @throws TooManyRequestsHttpException
     */
    public function denyIfExhausted(): void
    {
        $limit = $this->consume();

        if (null !== $limit && !$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()), 'Too many ride changes today.');
        }
    }

    private function consume(): ?RateLimit
    {
        $user = $this->security->getUser();

        if (!$user instanceof User || $user->hasRole('ROLE_ADMIN')) {
            return null;
        }

        return $this->rideChangeLimiter->create('user-' . $user->getId())->consume();
    }
}
