<?php declare(strict_types=1);

namespace App\Criticalmass\Image\HiddenPhoto;

use App\Criticalmass\RateLimit\ClientNetwork;
use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Wem das Berechnen einer privaten Bildfassung angerechnet wird: dem Konto und dem
 * Client-Netz. Gezaehlt wird nur, was wirklich gerechnet wird; vorhandene Fassungen
 * liefert die Route unbegrenzt aus. Ausserhalb einer Anfrage gilt nichts davon.
 */
class PrivateRenditionQuota
{
    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly Security $security,
        #[Target]
        private readonly RateLimiterFactoryInterface $privateImageRenditionLimiter,
    ) {
    }

    /**
     * @return list<string>
     */
    public function clients(): array
    {
        $request = $this->requestStack->getMainRequest();

        if (null === $request) {
            return [];
        }

        // Das Netz wie bei den oeffentlichen Fassungen: Beide Wege teilen sich seinen Anteil.
        $clients = [ClientNetwork::of($request)];
        $user = $this->security->getUser();

        if ($user instanceof User) {
            $clients[] = 'user-' . $user->getId();
        }

        return $clients;
    }

    /**
     * @throws TooManyRequestsHttpException
     */
    public function consume(): void
    {
        foreach ($this->clients() as $client) {
            $limit = $this->privateImageRenditionLimiter->create($client)->consume();

            if (!$limit->isAccepted()) {
                throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()), 'Zu viele neue Bildfassungen in kurzer Zeit.');
            }
        }
    }
}
