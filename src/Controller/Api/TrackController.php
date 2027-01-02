<?php declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\City;
use App\Criticalmass\Visibility\ContentVisibility;
use App\Criticalmass\DataQuery\Query\OpenPlaceQuery;
use App\Criticalmass\DataQuery\ListParameterConverter;
use App\Security\ApiToken\ApiAccess;
use App\Security\ApiToken\ApiScope;
use MalteHuebner\DataQueryBundle\DataQueryManager\DataQueryManagerInterface;
use App\Entity\Ride;
use App\Entity\Track;
use App\Event\Track\TrackDeletedEvent;
use App\Repository\TrackRepository;
use Doctrine\Persistence\ManagerRegistry;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class TrackController extends BaseController
{
    /**
     * Get a list of tracks which were uploaded to a specified ride.
     */
    #[Route(path: '/api/{citySlug}/{rideIdentifier}/listTracks', name: 'caldera_criticalmass_rest_track_ridelist', methods: ['GET'], priority: 190)]
    #[ApiAccess(ApiScope::TrackRead)]
    #[OA\Tag(name: 'Track')]
    #[OA\Parameter(name: 'citySlug', in: 'path', description: 'Slug of the city', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'rideIdentifier', in: 'path', description: 'Identifier of the ride (date or slug)', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 200, description: 'Returned when successful')]
    public function listRideTrackAction(Ride $ride): JsonResponse
    {
        $trackList = $this->managerRegistry->getRepository(Track::class)->findByRide($ride);

        return $this->createStandardResponse($trackList, ['groups' => ['api-public', 'track-color']]);
    }

    /**
     * Show details of a specified track.
     */
    #[Route(path: '/api/track/{id}', requirements: ['id' => '\d+'], name: 'caldera_criticalmass_rest_track_view', methods: ['GET'], priority: 200)]
    #[ApiAccess(ApiScope::TrackRead)]
    #[OA\Tag(name: 'Track')]
    #[OA\Parameter(name: 'id', in: 'path', description: 'Id of the track', required: true, schema: new OA\Schema(type: 'integer'))]
    #[OA\Response(response: 200, description: 'Returned when successful')]
    #[OA\Response(response: 404, description: 'Returned when the track does not exist, is disabled or deleted')]
    public function viewAction(int $id, TrackRepository $trackRepository, ContentVisibility $contentVisibility): JsonResponse
    {
        $track = $trackRepository->findPublicById($id);

        if (!$track || !$contentVisibility->isAccessible($track)) {
            throw new NotFoundHttpException('Track not found');
        }

        $groups = ['api-public'];

        if ($this->isGranted('ROLE_USER')) {
            $groups[] = 'api-private';
        }

        return $this->createStandardResponse($track, ['groups' => $groups]);
    }

    /**
     * Get a list of uploaded tracks.
     *
     * You may specify your query with the following parameters.
     *
     * <strong>List length</strong>
     *
     * The length of your results defaults to 10. Use <code>size</code> to request more or less results.
     *
     * <strong>Regional query parameters</strong>
     *
     * <ul>
     * <li><code>regionSlug</code>: Provide a slug like <code>schleswig-holstein</code> to retrieve only tracks from cities of this region.</li>
     * <li><code>citySlug</code>: Limit the resulting list to a city like <code>hamburg</code>, <code>new-york</code> or <code>muenchen</code>.</li>
     * </ul>
     *
     * <strong>Date-related query parameters</strong>
     *
     * <ul>
     * <li><code>year</code>: Retrieve only tracks of the provided <code>year</code>.</li>
     * <li><code>month</code>: Retrieve only tracks of the provided <code>year</code> and <code>month</code>. This will only work in combination with the previous <code>year</code> parameter.</li>
     * <li><code>day</code>: Limit the result list to a <code>day</code>. This parameter must be used with <code>year</code> and <code>month</code>.</li>
     * </ul>
     *
     * <strong>Order parameters</strong>
     *
     * Sort the resulting list with the parameter <code>orderBy</code> and choose from one of the following properties:
     *
     * <ul>
     * <li><code>id</code></li>
     * <li><code>creationDateTime</code></li>
     * <li><code>startDateTime</code></li>
     * <li><code>endDateTime</code></li>
     * <li><code>distance</code></li>
     * <li><code>points</code></li>
     * </ul>
     *
     * Specify the order direction with <code>orderDirection=asc</code> or <code>orderDirection=desc</code>.
     *
     * Apply <code>startValue</code> to deliver a value to start your ordered list with.
     */
    #[Route(path: '/api/track', name: 'caldera_criticalmass_rest_track_list', methods: ['GET'], priority: 200)]
    #[ApiAccess(ApiScope::TrackRead)]
    #[OA\Tag(name: 'Track')]
    #[OA\Parameter(name: 'regionSlug', in: 'query', description: 'Provide a region slug', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'citySlug', in: 'query', description: 'Provide a city slug', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'year', in: 'query', description: 'Limit the result set to this year.', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'month', in: 'query', description: 'Limit the result set to this month. Must be combined with year.', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'day', in: 'query', description: 'Limit the result set to this day.', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'orderBy', in: 'query', description: 'Choose a property to sort the list by.', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'orderDirection', in: 'query', description: 'Sort ascending or descending.', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'startValue', in: 'query', description: 'Start ordered list with provided value.', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'size', in: 'query', description: 'Length of resulting list. Defaults to 10, at most 500, with a token granting the scope 10000.', schema: new OA\Schema(type: 'integer'))]
    #[OA\Response(response: 200, description: 'Returned when successful')]
    public function listAction(Request $request, DataQueryManagerInterface $dataQueryManager, TrackRepository $trackRepository, ?City $city = null): JsonResponse
    {
        $queryParameterList = ListParameterConverter::convert($request, Track::class);

        // Eine abgeschaltete Stadt loest der CityValueResolver nur fuer die auf, die sie sehen duerfen.
        if (null !== $city && !$city->isEnabled()) {
            $queryParameterList->add(OpenPlaceQuery::PARAMETER, 'true');
        }

        $trackList = $dataQueryManager->query($queryParameterList, Track::class);
        $trackRepository->prefetchPolylines($trackList);

        $groups = ['api-public'];

        if ($this->isGranted('ROLE_USER')) {
            $groups[] = 'api-private';
        }

        return $this->createStandardResponse($trackList, ['groups' => $groups]);
    }

    /**
     * Delete a track.
     *
     * Marks the track as deleted. Requires edit permissions on the track.
     */
    #[Route('/api/track/{id}', requirements: ['id' => '\d+'], name: 'caldera_criticalmass_rest_track_delete', methods: ['DELETE'], priority: 200)]
    #[IsGranted('edit', 'track')]
    #[OA\Tag(name: 'Track')]
    #[OA\Parameter(name: 'id', in: 'path', description: 'Id of the track to delete', required: true, schema: new OA\Schema(type: 'integer'))]
    #[OA\Response(response: 302, description: 'Redirects to track list on success')]
    #[OA\Response(response: 403, description: 'Returned when user lacks edit permissions')]
    #[ApiAccess(ApiScope::TrackWrite)]
    public function deleteAction(Track $track, EventDispatcherInterface $eventDispatcher, ManagerRegistry $managerRegistry): Response
    {
        $this->denyForeignObject($track->getUser());

        $track->setDeleted(true);

        $managerRegistry->getManager()->flush();

        $eventDispatcher->dispatch(new TrackDeletedEvent($track), TrackDeletedEvent::NAME);

        if (null !== $this->apiTokenUser()) {
            return new JsonResponse(['status' => 'ok', 'deletedTrackId' => $track->getId()]);
        }

        return $this->redirectToRoute('caldera_criticalmass_track_list');
    }
}
