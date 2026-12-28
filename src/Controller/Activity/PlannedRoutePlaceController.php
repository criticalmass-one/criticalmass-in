<?php declare(strict_types=1);

namespace App\Controller\Activity;

use App\Controller\AbstractController;
use App\Criticalmass\PlaceSuggest\PlaceQuery;
use App\Criticalmass\PlaceSuggest\PlaceSuggesterInterface;
use App\Criticalmass\PlaceSuggest\PlaceSuggestException;
use App\Criticalmass\PlaceSuggest\PlaceSuggestion;
use App\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Ortsvorschläge für das Suchfeld des Routeneditors, während getippt wird.
 *
 * Der Browser fragt nur diesen Endpunkt, den Suchdienst fragt der Server
 * (`PlaceSuggesterInterface`). POST mit JSON statt GET, wie beim Abschnitts-Endpunkt:
 * Suchbegriff und Kartenmitte stünden sonst im Zugriffslog. Keine Antwort wiederholt
 * etwas aus der Anfrage.
 *
 * Antworten: 200 `{"places": [{"label", "detail", "lat", "lon", "bounds"?}]}` mit höchstens
 * fünf Einträgen (`bounds` ist `[Süd, Nord, West, Ost]`), 400 bei unbrauchbarer Anfrage,
 * 403 ohne gültiges Token, 429 mit `Retry-After`, wenn das Kontingent leer ist, 503 ohne
 * Dienst oder wenn er nicht antwortet. Auf alles außer 200 zeigt das Feld nichts an.
 *
 * Die Sitzung bleibt hier gesperrt, anders als beim Abschnitts-Endpunkt: Die Frist des
 * Dienstes ist kurz (`PhotonPlaceSuggester::DEADLINE_SECONDS`), und das Freigeben braucht
 * die Prüfung auf eine inzwischen beendete Sitzung.
 */
#[IsGranted('ROLE_ACTIVITIES')]
class PlannedRoutePlaceController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'planned_route_places';

    #[Route('/aktivitaeten/routen/orte', name: 'caldera_planned_route_places', methods: ['POST'], priority: 260)]
    public function placesAction(
        Request $request,
        #[CurrentUser] User $user,
        PlaceSuggesterInterface $suggester,
        #[Target] RateLimiterFactoryInterface $placeSuggestLimiter,
    ): JsonResponse {
        // Der Körper ist JSON, das Token reist deshalb als Kopfzeile.
        if (!$this->isCsrfTokenValid(self::CSRF_TOKEN_ID, (string) $request->headers->get('X-CSRF-Token', ''))) {
            return $this->answer(Response::HTTP_FORBIDDEN);
        }

        $query = PlaceQuery::fromJson($request->getContent());

        if (null === $query) {
            return $this->answer(Response::HTTP_BAD_REQUEST);
        }

        if (!$suggester->isAvailable()) {
            return $this->answer(Response::HTTP_SERVICE_UNAVAILABLE);
        }

        // Gezählt wird jede Anfrage, auch die aus dem Zwischenspeicher.
        $limit = $placeSuggestLimiter->create('user-' . $user->getId())->consume();

        if (!$limit->isAccepted()) {
            $response = $this->answer(Response::HTTP_TOO_MANY_REQUESTS);
            $response->headers->set('Retry-After', (string) max(1, $limit->getRetryAfter()->getTimestamp() - time()));

            return $response;
        }

        try {
            $places = $suggester->suggest($query);
        } catch (PlaceSuggestException) {
            return $this->answer(Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return $this->answer(Response::HTTP_OK, [
            'places' => array_map(static fn (PlaceSuggestion $place): array => $place->toArray(), array_slice($places, 0, PlaceSuggesterInterface::MAX_PLACES)),
        ]);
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
