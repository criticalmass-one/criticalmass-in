<?php declare(strict_types=1);

namespace App\Criticalmass\City;

use App\Entity\City;
use App\Security\ServiceToken\ServiceToken;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Entscheidet, wer eine abgeschaltete Stadt noch erreicht: nur die
 * Administration und die eigenen Dienste (X-Criticalmass-Token), ueber die sie
 * sich auch wieder einschalten laesst. Fuer alle anderen gibt es sie nicht.
 */
class CityVisibility
{
    public function __construct(
        private readonly AuthorizationCheckerInterface $authorizationChecker,
        private readonly RequestStack $requestStack,
        private readonly ServiceToken $serviceToken,
    ) {
    }

    public function isVisible(City $city): bool
    {
        return $city->isEnabled() || $this->isPrivileged();
    }

    public function isPrivileged(): bool
    {
        $request = $this->requestStack->getMainRequest();

        if (null !== $request && $this->serviceToken->istGueltig($request)) {
            return true;
        }

        return $this->authorizationChecker->isGranted('ROLE_ADMIN');
    }

    /**
     * Fuer Seiten, die statt der Stadt nur etwas aus ihr als Argument nehmen und
     * deshalb nicht durch den CityValueResolver laufen.
     *
     * @throws NotFoundHttpException
     */
    public function denyUnlessVisible(?City $city): void
    {
        if (null !== $city && !$this->isVisible($city)) {
            throw new NotFoundHttpException('City not found');
        }
    }
}
