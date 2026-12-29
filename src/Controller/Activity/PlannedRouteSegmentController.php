<?php declare(strict_types=1);

namespace App\Controller\Activity;

use App\Controller\AbstractController;
use App\Criticalmass\PlannedRoute\RouteGeometry;
use App\Criticalmass\PlannedRoute\Routing\RoutedSegment;
use App\Criticalmass\PlannedRoute\Routing\SegmentRequestException;
use App\Criticalmass\PlannedRoute\Routing\SegmentRequestParser;
use App\Criticalmass\PlannedRoute\Routing\SegmentRouterInterface;
use App\Criticalmass\PlannedRoute\Routing\SegmentRoutingException;
use App\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Rechnet für den Routeneditor Abschnitte entlang von Wegen.
 *
 * POST mit JSON statt GET: Anfang und Ende eines Abschnitts sind oft die Haustür und
 * stünden sonst im Zugriffslog. Aus demselben Grund nennt keine Antwort und keine
 * Ausnahme hier eine Koordinate.
 *
 * Antworten: 200 mit einem Eintrag je Abschnitt (null, wo kein Weg gefunden wurde;
 * `{"failed": true}`, wo der Dienst nur für diesen Abschnitt ausgefallen ist;
 * `{"failed": true, "timeout": true}`, wo er die Rechnung nach seiner eigenen Frist
 * abgebrochen hat — dafür fragt der Editor nicht von selbst erneut),
 * 400 bei unbrauchbarer Anfrage, 403 ohne gültiges Token oder wenn die Sitzung während
 * des Rechnens endete, 429 mit `Retry-After`, wenn das Kontingent leer ist oder für das
 * Konto schon gerechnet wird, 503 ohne Routing-Dienst oder wenn er für keinen Abschnitt
 * antwortet. Auf 429 wartet der Editor und holt nach; auf 503 und auf ausgefallene
 * Abschnitte versucht er es noch zweimal und zeigt dann „Erneut versuchen“
 * (assets/lib/route_segment_queue.js).
 *
 * Die Streckenführung (`preference`) reist neben dem Profil mit. „Viele Höhenmeter“ rechnet
 * je Abschnitt vier Kandidaten: Ein Aufruf nimmt dann nur einen Abschnitt und zählt im
 * Kontingent vierfach.
 *
 * Je Konto rechnet nur ein Aufruf zugleich. Der Routing-Dienst hat so viele Threads, wie
 * ein Aufruf Abschnitte zugleich schickt (`BRouterClient::PARALLEL`), und bricht bei mehr
 * Verbindungen die älteste Rechnung ab. Zwei Fenster des Editors oder ein Neuladen,
 * während der alte Aufruf noch rechnet, brächten ihn sonst darüber.
 */
#[IsGranted('ROLE_ACTIVITIES')]
class PlannedRouteSegmentController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'planned_route_segment';

    /** Die Sperre je Konto heißt so, gefolgt von der Nummer des Kontos. */
    public const string LOCK_PREFIX = 'route-segment-';

    /** So lange wartet ein Aufruf darauf, dass der vorige desselben Kontos fertig ist. */
    public const float LOCK_WAIT_SECONDS = 1.0;

    /** Länger als die Frist des Routing-Clients; freigegeben wird die Sperre ohnehin selbst. */
    private const float LOCK_TTL_SECONDS = 30.0;

    private const int LOCK_POLL_MICROSECONDS = 50_000;

    #[Route('/aktivitaeten/routen/abschnitt', name: 'caldera_planned_route_segment', methods: ['POST'], priority: 260)]
    public function segmentAction(
        Request $request,
        #[CurrentUser] User $user,
        SegmentRequestParser $parser,
        SegmentRouterInterface $router,
        #[Target] RateLimiterFactoryInterface $routeSegmentLimiter,
        TokenStorageInterface $tokenStorage,
        LockFactory $lockFactory,
    ): JsonResponse {
        // Der Körper ist JSON, das Token reist deshalb als Kopfzeile.
        if (!$this->isCsrfTokenValid(self::CSRF_TOKEN_ID, (string) $request->headers->get('X-CSRF-Token', ''))) {
            return $this->answer(Response::HTTP_FORBIDDEN);
        }

        try {
            $batch = $parser->parse($request->getContent());
        } catch (SegmentRequestException) {
            return $this->answer(Response::HTTP_BAD_REQUEST);
        }

        if (!$router->isAvailable()) {
            return $this->answer(Response::HTTP_SERVICE_UNAVAILABLE);
        }

        // Die Sitzung liegt in einer Datei und bleibt bis zum Ende der Anfrage gesperrt.
        // Ohne Freigabe warteten alle anderen Anfragen des Kontos, solange hier gewartet
        // und gerechnet wird.
        $session = $request->hasSession() && $request->getSession()->isStarted() ? $request->getSession() : null;
        $sessionId = $session?->getId();
        $session?->save();

        $routed = null;
        $retryAfter = null;
        $lock = $lockFactory->createLock(self::LOCK_PREFIX . $user->getId(), self::LOCK_TTL_SECONDS);

        if ($this->acquire($lock)) {
            try {
                // Gezählt wird je Rechnung am Dienst, nicht je Aufruf — ein Abschnitt mit
                // Alternativen sind mehrere — und erst mit der Sperre: Wer nur auf den vorigen
                // Aufruf wartet, verbraucht kein Kontingent. Den zweiten Versuch mit Treppen, den
                // der Client für `mtb` nach „kein Weg“ anhängt, zählt niemand: höchstens eine
                // weitere Rechnung je Abschnitt, und der Editor merkt sich „kein Weg“.
                $limit = $routeSegmentLimiter->create('user-' . $user->getId())->consume(count($batch->segments) * $batch->preference->alternatives());

                if ($limit->isAccepted()) {
                    try {
                        $routed = $router->route($batch->profile, $batch->segments, $batch->preference);
                    } catch (SegmentRoutingException) {
                        // Bleibt null: 503.
                    }
                } else {
                    $retryAfter = max(1, $limit->getRetryAfter()->getTimestamp() - time());
                }
            } finally {
                $lock->release();
            }
        } else {
            $retryAfter = 1;
        }

        // Am Ende der Anfrage schreibt Symfony die Anmeldung in die Sitzung zurück und
        // öffnet sie dafür neu. Hat sich das Konto inzwischen abgemeldet, gibt es die alte
        // Sitzung nicht mehr; PHP vergäbe eine neue Nummer, und die Anmeldung landete darin —
        // der Browser wäre wieder angemeldet. Deshalb hier selbst öffnen und nachsehen.
        if (null !== $session) {
            $session->start();

            if ($session->getId() !== $sessionId) {
                $tokenStorage->setToken(null);
                $session->invalidate();

                return $this->answer(Response::HTTP_FORBIDDEN);
            }
        }

        if (null !== $retryAfter) {
            $response = $this->answer(Response::HTTP_TOO_MANY_REQUESTS);
            $response->headers->set('Retry-After', (string) $retryAfter);

            return $response;
        }

        if (null === $routed) {
            return $this->answer(Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return $this->answer(Response::HTTP_OK, ['segments' => array_map(static function (?RoutedSegment $segment): ?array {
            // Ausgefallen ist nicht „kein Weg“: Der Editor fragt dafür noch einmal.
            if (null !== $segment && $segment->failed) {
                return $segment->timedOut ? ['failed' => true, 'timeout' => true] : ['failed' => true];
            }

            return null !== $segment && count($segment->points) > 1 ? [
                'polyline' => RouteGeometry::encodePolyline($segment->points),
                'elevations' => RouteGeometry::elevations($segment->points),
            ] : null;
        }, $routed)]);
    }

    /**
     * Holt die Sperre des Kontos und wartet dafür kurz. Die echte Uhr, nicht die gestellte
     * der Tests: Gewartet wird auf einen anderen Prozess.
     */
    private function acquire(LockInterface $lock): bool
    {
        $deadline = \microtime(true) + self::LOCK_WAIT_SECONDS;

        while (!$lock->acquire(false)) {
            if (\microtime(true) >= $deadline) {
                return false;
            }

            \usleep(self::LOCK_POLL_MICROSECONDS);
        }

        return true;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function answer(int $status, array $data = []): JsonResponse
    {
        $response = new JsonResponse((object) $data, $status);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
