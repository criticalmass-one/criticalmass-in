<?php declare(strict_types=1);

namespace App\Criticalmass\RateLimit;

use App\Entity\City;
use App\Entity\CityCycle;
use App\Entity\Ride;
use App\Entity\Subride;
use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Tagesgrenzen je Konto fuer neue Staedte, Zyklen, Touren und Mini-Masses, auf der
 * Webseite und mit API-Token aus demselben Eimer.
 *
 * Administratoren sind ausgenommen, eigene Dienste ebenso: Sie weisen sich mit dem
 * Dienst-Token aus und haben kein Konto. Ueber MCP legen nur Administratoren etwas
 * an. Touren aus einem Zyklus zaehlt cycle_execute.
 */
class CreationLimit
{
    public const string MESSAGE = 'Du hast heute schon sehr viel angelegt. Bitte versuche es später noch einmal.';

    public function __construct(
        private readonly Security $security,
        #[Target] private readonly RateLimiterFactoryInterface $createCityLimiter,
        #[Target] private readonly RateLimiterFactoryInterface $createCycleLimiter,
        #[Target] private readonly RateLimiterFactoryInterface $createRideLimiter,
        #[Target] private readonly RateLimiterFactoryInterface $createSubrideLimiter,
    ) {
    }

    /**
     * Nach isValid() aufrufen. Bei einer Absage steht der Grund am Formular, die
     * Eingaben bleiben stehen.
     */
    public function accept(FormInterface $form, City|CityCycle|Ride|Subride $entity): bool
    {
        if ($this->consume($entity, 1)?->isAccepted() ?? true) {
            return true;
        }

        $form->addError(new FormError(self::MESSAGE));

        return false;
    }

    /**
     * @throws TooManyRequestsHttpException
     */
    public function denyIfExhausted(City|CityCycle|Ride|Subride $entity, int $count = 1): void
    {
        $limit = $this->consume($entity, $count);

        if (null !== $limit && !$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()), 'Too many new entries today.');
        }
    }

    private function consume(City|CityCycle|Ride|Subride $entity, int $count): ?RateLimit
    {
        $user = $this->security->getUser();

        if (!$user instanceof User || $user->hasRole('ROLE_ADMIN')) {
            return null;
        }

        $factory = match (true) {
            $entity instanceof City => $this->createCityLimiter,
            $entity instanceof CityCycle => $this->createCycleLimiter,
            $entity instanceof Ride => $this->createRideLimiter,
            $entity instanceof Subride => $this->createSubrideLimiter,
        };
        $limiter = $factory->create('user-' . $user->getId());

        // Mehr als den ganzen Eimer auf einmal lehnt der Limiter mit einer Ausnahme ab.
        return $limiter->consume(min($count, $limiter->consume(0)->getLimit()));
    }
}
