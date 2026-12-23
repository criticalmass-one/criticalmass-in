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
 * Antworten: 200 mit einem Eintrag je Abschnitt (null, wo kein Weg gefunden wurde),
 * 400 bei unbrauchbarer Anfrage, 403 ohne gültiges Token oder wenn die Sitzung während
 * des Rechnens endete, 429 mit `Retry-After`, wenn das Kontingent leer ist, 503 ohne
 * Routing-Dienst. Auf 429 wartet der Editor und holt nach, auf 503 zeichnet er gerade
 * Linien.
 */
#[IsGranted('ROLE_ACTIVITIES')]
class PlannedRouteSegmentController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'planned_route_segment';

    #[Route('/aktivitaeten/routen/abschnitt', name: 'caldera_planned_route_segment', methods: ['POST'], priority: 260)]
    public function segmentAction(
        Request $request,
        #[CurrentUser] User $user,
        SegmentRequestParser $parser,
        SegmentRouterInterface $router,
        #[Target] RateLimiterFactoryInterface $routeSegmentLimiter,
        TokenStorageInterface $tokenStorage,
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

        // Gezählt wird je Abschnitt, nicht je Aufruf.
        $limit = $routeSegmentLimiter->create('user-' . $user->getId())->consume(count($batch->segments));

        if (!$limit->isAccepted()) {
            $response = $this->answer(Response::HTTP_TOO_MANY_REQUESTS);
            $response->headers->set('Retry-After', (string) max(1, $limit->getRetryAfter()->getTimestamp() - time()));

            return $response;
        }

        // Die Sitzung liegt in einer Datei und bleibt bis zum Ende der Anfrage gesperrt.
        // Ohne Freigabe warteten alle anderen Anfragen des Kontos, solange gerechnet wird.
        $session = $request->hasSession() && $request->getSession()->isStarted() ? $request->getSession() : null;
        $sessionId = $session?->getId();
        $session?->save();

        try {
            $routed = $router->route($batch->profile, $batch->segments);
        } catch (SegmentRoutingException) {
            $routed = null;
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

        if (null === $routed) {
            return $this->answer(Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return $this->answer(Response::HTTP_OK, ['segments' => array_map(static fn (?RoutedSegment $segment): ?array => null !== $segment && count($segment->points) > 1 ? [
            'polyline' => RouteGeometry::encodePolyline($segment->points),
            'elevations' => RouteGeometry::elevations($segment->points),
        ] : null, $routed)]);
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
