<?php declare(strict_types=1);

namespace App\EventSubscriber;

use App\Criticalmass\RateLimit\ClientNetwork;
use App\Security\RequestPath;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Drosselt die vier Passkey-Endpunkte pro Client-IP. Die echte IP setzt trusted_proxies
 * voraus. Anfragen nach Anmeldeoptionen für ein bestimmtes Konto lehnt er ab.
 *
 * Ein Subscriber statt der Drosselung im Controller, weil die Controller vom Bundle
 * kommen und uns nicht gehören. Symfonys `login_throttling` an der Firewall wäre die
 * elegantere Variante, würde aber Magic Link und OAuth gleich mitdrosseln.
 *
 * Passkeys lassen sich nicht erraten, hier geht es also nicht um Brute Force, sondern um
 * Rechenlast: jede Anmeldung prüft eine Signatur. Die Grenzen sind entsprechend weit
 * gesetzt, damit sie hinter geteilten Adressen (Mobilfunk, Firmennetze) nicht im
 * Alltagsbetrieb zuschlagen.
 */
final class PasskeyRateLimitSubscriber implements EventSubscriberInterface
{
    public function __construct(
        #[Target] private readonly RateLimiterFactoryInterface $passkeyLimiter,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onKernelRequest', 16],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();

        if (!RequestPath::startsWith($request, '/passkey/')) {
            return;
        }

        $limit = $this->passkeyLimiter->create(ClientNetwork::of($request))->consume();

        if (false === $limit->isAccepted()) {
            throw new TooManyRequestsHttpException(
                max(0, $limit->getRetryAfter()->getTimestamp() - time()),
                'Zu viele Passkey-Anfragen. Bitte versuche es später erneut.',
            );
        }

        // Angemeldet wird ohne Kennung, der Browser bietet die passenden Passkeys selbst an.
        if (RequestPath::startsWith($request, '/passkey/login/options') && self::namesAccount($request)) {
            throw new BadRequestHttpException('The username is not supported.');
        }
    }

    private static function namesAccount(Request $request): bool
    {
        $body = json_decode($request->getContent(), true);

        return \is_array($body) && isset($body['username']);
    }
}
