<?php declare(strict_types=1);

namespace App\EventSubscriber;

use App\Criticalmass\RateLimit\ClientNetwork;
use App\Entity\ApiToken;
use App\Security\ApiToken\ApiTokenAuthenticator;
use App\Security\ApiToken\ApiTokenRequestMatcher;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;

/**
 * Drosselt schreibende Zugriffe (POST/PUT/PATCH/DELETE) auf die anonyme
 * /api-Firewall (#1392), lesende deutlich weiter (api_read). Die echte IP setzt
 * trusted_proxies voraus.
 *
 * Wer sich mit dem vereinbarten Token ausweist, bekommt ein eigenes, weites
 * Kontingent. Das ist kein Nachlass, sondern eine Berichtigung: Der naechtliche
 * Aktivitaetslauf schickt **eine Anfrage je Stadt** an
 * POST /api/city/{slug}/activity, bei ueber 700 Staedten gegen ein Kontingent
 * von 120 je 15 Minuten. Er wiederholt bei 429, wodurch sich der Lauf auf
 * anderthalb Stunden streckte, rund 50 Staedte je Nacht ausfielen und seit dem
 * 25. Juli 17.159 Fehlermeldungen aufliefen — etwa 730 pro Nacht.
 *
 * Die Bremse fuer alle anderen bleibt unveraendert; sie ist das Einzige, was
 * vor dieser Firewall steht.
 *
 * Nutzer-Tokens (Authorization: Bearer cm_…) zaehlen nicht im Eimer der IP,
 * sondern nach der Anmeldung je Token (Fund G16 vom 21.12.2026): Vorher lief
 * die Drossel vor der Firewall und anonyme Schreibversuche leerten den Eimer
 * aller Token-Nutzer hinter derselben IP. Vor der Anmeldung zaehlt fuer
 * Anfragen mit Token nur, wie oft ein Token von dieser Adresse schon
 * abgelehnt wurde — so laesst sich auch nicht unbegrenzt raten.
 *
 * Alle IP-Schluessel laufen ueber ClientNetwork (IPv6 je /64, Fund G18).
 */
final class ApiRateLimitSubscriber implements EventSubscriberInterface
{
    private const WRITE_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    public const TOKEN_HEADER = 'X-Criticalmass-Token';

    public function __construct(
        #[Target] private readonly RateLimiterFactoryInterface $apiWriteLimiter,
        #[Target] private readonly RateLimiterFactoryInterface $apiWriteTrustedLimiter,
        private readonly string $eigenerDienstToken = '',
        #[Target] private readonly ?RateLimiterFactoryInterface $apiWriteTokenLimiter = null,
        #[Target] private readonly ?RateLimiterFactoryInterface $apiTokenFailureLimiter = null,
        #[Target] private readonly ?RateLimiterFactoryInterface $apiReadLimiter = null,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // Vor der Firewall (8): anonyme Anfragen und abgewiesene Tokens.
            KernelEvents::REQUEST => [
                ['onKernelRequest', 16],
                // Nach der Firewall: angemeldete Nutzer-Tokens, je Token.
                ['onAuthenticatedRequest', 7],
            ],
            LoginFailureEvent::class => 'onLoginFailure',
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();

        if (!str_starts_with($request->getPathInfo(), '/api/')) {
            return;
        }

        if (null !== $this->apiTokenFailureLimiter && null !== ApiTokenRequestMatcher::extract($request)) {
            // Nur nachsehen, nichts verbrauchen: Gezaehlt wird erst die
            // Ablehnung (onLoginFailure), ein gueltiges Token kostet hier nichts.
            $failures = $this->apiTokenFailureLimiter->create(ClientNetwork::of($request))->consume(0);

            if (0 === $failures->getRemainingTokens()) {
                $this->reject($failures, 'Too many rejected API tokens.');
            }

            return;
        }

        if (!\in_array($request->getMethod(), self::WRITE_METHODS, true)) {
            if (!$this->istEigenerDienst($request)) {
                $this->limitRead($request, ClientNetwork::of($request));
            }

            return;
        }

        $limit = $this->istEigenerDienst($request)
            ? $this->apiWriteTrustedLimiter->create('eigener-dienst')->consume()
            : $this->apiWriteLimiter->create(ClientNetwork::of($request))->consume();

        if (false === $limit->isAccepted()) {
            $this->reject($limit, 'API rate limit exceeded.');
        }
    }

    public function onAuthenticatedRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();

        if (!str_starts_with($request->getPathInfo(), '/api/')) {
            return;
        }

        $apiToken = $request->attributes->get(ApiTokenAuthenticator::REQUEST_ATTRIBUTE);

        // Ein widerrufenes Token endet schon in der Firewall mit 401.
        if (!$apiToken instanceof ApiToken || $apiToken->isRevoked()) {
            return;
        }

        $key = 'token-' . $apiToken->getId();

        if (!\in_array($request->getMethod(), self::WRITE_METHODS, true)) {
            $this->limitRead($request, $key);

            return;
        }

        $limit = $this->apiWriteTokenLimiter?->create($key)->consume();

        if (false === $limit?->isAccepted()) {
            $this->reject($limit, 'API rate limit exceeded.');
        }
    }

    public function onLoginFailure(LoginFailureEvent $event): void
    {
        if (null === $this->apiTokenFailureLimiter) {
            return;
        }

        $request = $event->getRequest();

        if (!str_starts_with($request->getPathInfo(), '/api/') || null === ApiTokenRequestMatcher::extract($request)) {
            return;
        }

        $this->apiTokenFailureLimiter->create(ClientNetwork::of($request))->consume();
    }

    private function limitRead(Request $request, string $key): void
    {
        // CORS-Preflight liest nichts.
        if ($request->isMethod('OPTIONS')) {
            return;
        }

        $limit = $this->apiReadLimiter?->create($key)->consume();

        if (false === $limit?->isAccepted()) {
            $this->reject($limit, 'API rate limit exceeded.');
        }
    }

    private function reject(RateLimit $limit, string $message): never
    {
        throw new TooManyRequestsHttpException(
            max(0, $limit->getRetryAfter()->getTimestamp() - time()),
            $message,
        );
    }

    /**
     * Ein leer gelassenes Token gilt nie als Uebereinstimmung — sonst wuerde
     * eine vergessene Konfiguration jeden Absender ohne Kopfzeile
     * durchwinken.
     */
    private function istEigenerDienst(Request $request): bool
    {
        if ('' === $this->eigenerDienstToken) {
            return false;
        }

        $mitgeschickt = $request->headers->get(self::TOKEN_HEADER, '');

        if ('' === $mitgeschickt) {
            return false;
        }

        return hash_equals($this->eigenerDienstToken, $mitgeschickt);
    }
}
