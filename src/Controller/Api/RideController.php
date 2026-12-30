<?php declare(strict_types=1);

namespace App\Controller\Api;

use App\Criticalmass\DataQuery\ListParameterConverter;
use App\Criticalmass\DataQuery\Query\OpenPlaceQuery;
use App\Criticalmass\Moderation\LockedChange;
use App\Criticalmass\RateLimit\CreationLimit;
use App\Criticalmass\RateLimit\RideChangeLimit;
use App\Criticalmass\Util\RideIdentifier;
use App\Security\ApiToken\ApiScope;
use App\Security\ApiToken\ApiAccess;
use App\Security\ApiToken\ApiGrant;
use MalteHuebner\DataQueryBundle\DataQueryManager\DataQueryManagerInterface;
use App\Entity\City;
use App\Entity\Ride;
use App\Repository\RideRepository;
use OpenApi\Attributes as OA;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

class RideController extends BaseController
{
    /** So viele Touren mit `extended` haelt ein Aufruf hoechstens zugleich im Speicher. */
    private const int EXTENDED_CHUNK_SIZE = 500;

    /**
     * Retrieve information about a ride identified by <code>rideIdentifier</code> of a city identified by <code>citySlug</code>.
     *
     * As the parameter <code>citySlug</code> is just a string like <code>hamburg-harburg</code> or <code>muenchen</code> the parameter <code>rideIdentifier</code> is either the date of the ride like <code>2011-06-24</code> or a special identifier like <code>kidical-mass-hamburg-september-2019</code>.
     */
    #[Route(path: '/api/{citySlug}/{rideIdentifier}', name: 'caldera_criticalmass_rest_ride_show', methods: ['GET'], priority: 170)]
    #[ApiAccess(ApiScope::RideRead)]
    #[OA\Tag(name: 'Ride')]
    #[OA\Parameter(name: 'citySlug', in: 'path', description: 'Provide a city slug', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'rideIdentifier', in: 'path', description: 'Identify the requested ride', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 200, description: 'Returned when successful')]
    public function showAction(Ride $ride): JsonResponse
    {
        $context = ['groups' => 'ride-details'];

        return $this->createStandardResponse($ride, $context);
    }

    /**
     * Retrieve information about the current ride of a city identified by <code>citySlug</code>.
     */
    #[Route(path: '/api/{citySlug}/current', name: 'caldera_criticalmass_rest_ride_show_current', methods: ['GET'], priority: 190)]
    #[ApiAccess(ApiScope::RideRead)]
    #[OA\Tag(name: 'Ride')]
    #[OA\Parameter(name: 'citySlug', in: 'path', description: 'Provide a city slug', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 200, description: 'Returned when successful')]
    public function showCurrentAction(Request $request, City $city): JsonResponse
    {
        $cycleMandatory = $request->query->getBoolean('cycleMandatory', false);
        $slugsAllowed = $request->query->getBoolean('slugsAllowed', true);

        $ride = $this->managerRegistry->getRepository(Ride::class)->findCurrentRideForCity($city, $cycleMandatory, $slugsAllowed);

        if (!$ride) {
            return new JsonResponse([], JsonResponse::HTTP_OK, []);
        }

        return $this->createStandardResponse($ride, ['groups' => ['ride-details']]);
    }

    /**
     * Get a list of critical mass rides.
     *
     * Without a token, exactly these parameters are accepted: <code>centerLatitude</code>, <code>centerLongitude</code>, <code>radius</code> (at most 20 kilometers), <code>year</code> and <code>month</code>, all of them required, and optionally <code>extended</code>. Everything else needs a token with the scope <code>ride:read</code>. Such a query returns at most <code>id</code>, <code>slug</code>, <code>title</code>, <code>description</code>, <code>date_time</code>, <code>location</code>, <code>latitude</code>, <code>longitude</code>, <code>estimated_participants</code>, <code>estimated_distance</code>, <code>estimated_duration</code>, <code>enabled</code>, <code>disabled_reason</code>, <code>disabled_reason_message</code> and <code>ride_type</code>, and with <code>extended</code> the <code>city</code> with <code>id</code>, <code>name</code> and <code>timezone</code>.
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
     * <li><code>regionSlug</code>: Provide a slug like <code>schleswig-holstein</code> to retrieve only rides from cities of this region.</li>
     * <li><code>citySlug</code>: Limit the resulting list to a city like <code>hamburg</code>, <code>new-york</code> or <code>muenchen</code>.</li>
     * </ul>
     *
     * <strong>Date-related query parameters</strong>
     *
     * <ul>
     * <li><code>year</code>: Retrieve only rides of the provided <code>year</code>.</li>
     * <li><code>month</code>: Retrieve only rides of the provided <code>year</code> and <code>month</code>. This will only work in combination with the previous <code>year</code> parameter.</li>
     * <li><code>day</code>: Limit the result list to a <code>day</code>. This parameter must be used with <code>year</code> and <code>month</code>.</li>
     * </ul>
     *
     * <strong>Geo query parameters</strong>
     *
     * <ul>
     * <li>Radius query: Specify <code>centerLatitude</code>, <code>centerLongitude</code> and a <code>radius</code> to retrieve all results within this circle.</li>
     * <li>Bounding Box query: Fetch all rides in the box described by <code>bbNorthLatitude</code>, <code>bbEastLongitude</code> and <code>bbSouthLatitude</code>, <code>bbWestLongitude</code>.
     * </ul>
     *
     * <strong>Ride Type parameters</strong>
     *
     * For <code>rideType</code>, specify any of the following:
     *
     * <ul>
     * <li><code>critical_mass</code></li>
     * <li><code>kidical_mass</code></li>
     * <li><code>night_ride</code></li>
     * <li><code>lunch_ride</code></li>
     * <li><code>dawn_ride</code></li>
     * <li><code>dusk_ride</code></li>
     * <li><code>demonstration</code></li>
     * <li><code>alleycat</code></li>
     * <li><code>tour</code></li>
     * <li><code>event</code></li>
     * </ul>
     *
     * <strong>Order parameters</strong>
     *
     * Sort the resulting list with the parameter <code>orderBy</code> and choose from one of the following properties:
     *
     * <ul>
     * <li><code>id</code></li>
     * <li><code>slug</code></li>
     * <li><code>title</code></li>
     * <li><code>description</code></li>
     * <li><code>socialDescription</code></li>
     * <li><code>latitude</code></li>
     * <li><code>longitude</code></li>
     * <li><code>estimatedParticipants</code></li>
     * <li><code>estimatedDuration</code></li>
     * <li><code>estimatedDistance</code></li>
     * <li><code>dateTime</code></li>
     * </ul>
     *
     * Specify the order direction with <code>orderDirection=asc</code> or <code>orderDirection=desc</code>.
     *
     * You may use the <code>distanceOrderDirection</code> parameter in combination with the radius query to sort the result list by the ride's distance to the center coord.
     *
     * Apply <code>startValue</code> to deliver a value to start your ordered list with.
     */
    #[Route(path: '/api/ride', name: 'caldera_criticalmass_rest_ride_list', methods: ['GET'], priority: 200)]
    #[ApiAccess(ApiScope::RideRead)]
    #[OA\Tag(name: 'Ride')]
    #[OA\Parameter(name: 'regionSlug', in: 'query', description: 'Provide a region slug', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'citySlug', in: 'query', description: 'Provide a city slug', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'rideType', in: 'query', description: 'Limit to a type of events', schema: new OA\Schema(type: 'array', items: new OA\Items(type: 'string')))]
    #[OA\Parameter(name: 'year', in: 'query', description: 'Limit the result set to this year.', schema: new OA\Schema(type: 'integer'))]
    #[OA\Parameter(name: 'month', in: 'query', description: 'Limit the result set to this month. Must be combined with year.', schema: new OA\Schema(type: 'integer'))]
    #[OA\Parameter(name: 'day', in: 'query', description: 'Limit the result set to this day.', schema: new OA\Schema(type: 'integer'))]
    #[OA\Parameter(name: 'centerLatitude', in: 'query', description: 'Latitude of a coordinate to search rides around in a given radius.', schema: new OA\Schema(type: 'number'))]
    #[OA\Parameter(name: 'centerLongitude', in: 'query', description: 'Longitude of a coordinate to search rides around in a given radius.', schema: new OA\Schema(type: 'number'))]
    #[OA\Parameter(name: 'radius', in: 'query', description: 'Radius to look around for rides.', schema: new OA\Schema(type: 'number'))]
    #[OA\Parameter(name: 'bbEastLongitude', in: 'query', description: 'East longitude of a bounding box to look for rides.', schema: new OA\Schema(type: 'number'))]
    #[OA\Parameter(name: 'bbWestLongitude', in: 'query', description: 'West longitude of a bounding box to look for rides.', schema: new OA\Schema(type: 'number'))]
    #[OA\Parameter(name: 'bbNorthLatitude', in: 'query', description: 'North latitude of a bounding box to look for rides.', schema: new OA\Schema(type: 'number'))]
    #[OA\Parameter(name: 'bbSouthLatitude', in: 'query', description: 'South latitude of a bounding box to look for rides.', schema: new OA\Schema(type: 'number'))]
    #[OA\Parameter(name: 'orderBy', in: 'query', description: 'Choose a property to sort the list by.', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'orderDirection', in: 'query', description: 'Sort ascending or descending.', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'distanceOrderDirection', in: 'query', description: 'Enable distance sorting in combination with radius query.', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'startValue', in: 'query', description: 'Start ordered list with provided value.', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'extended', in: 'query', description: 'Set true to retrieve a more detailed list.', schema: new OA\Schema(type: 'boolean'))]
    #[OA\Parameter(name: 'size', in: 'query', description: 'Length of resulting list. Defaults to 10, at most 1000 (extended: 500), with a token granting the scope 10000 (extended: 5000). Once the API scopes are enforced, it needs a token.', schema: new OA\Schema(type: 'integer'))]
    #[OA\Response(response: 200, description: 'Returned when successful')]
    #[OA\Response(response: 401, description: 'Returned when the query needs a token')]
    #[OA\Response(response: 403, description: 'Returned when the token lacks the scope ride:read')]
    public function listAction(
        Request $request,
        DataQueryManagerInterface $dataQueryManager,
        RideRepository $rideRepository,
        #[Autowire('%env(bool:API_SCOPES_ENFORCED)%')] bool $scopesEnforced,
        ?City $city = null,
    ): JsonResponse {
        $queryParameterList = ListParameterConverter::convert($request, Ride::class);

        // Eine abgeschaltete Stadt loest der CityValueResolver nur fuer die auf, die sie sehen duerfen.
        if (null !== $city && !$city->isEnabled()) {
            $queryParameterList->add(OpenPlaceQuery::PARAMETER, 'true');
        }

        $rideList = $dataQueryManager->query($queryParameterList, Ride::class);

        $extended = $request->query->getBoolean('extended');

        if ($scopesEnforced && !ApiGrant::isGranted($request)) {
            return $this->createStandardResponse($rideList, ['groups' => $extended
                ? [Ride::PUBLIC_LIST_GROUP, Ride::PUBLIC_EXTENDED_LIST_GROUP]
                : [Ride::PUBLIC_LIST_GROUP]]);
        }

        $groups = ['ride-list'];

        if ($extended) {
            $groups[] = 'extended-ride-list';

            if (\count($rideList) > self::EXTENDED_CHUNK_SIZE) {
                return $this->createChunkedResponse($rideList, $rideRepository, ['groups' => $groups]);
            }

            $rideRepository->prefetchExtendedListAssociations($rideList);
        }

        return $this->createStandardResponse($rideList, ['groups' => $groups]);
    }

    /**
     * Gibt lange Listen mit `extended` portionsweise aus. An den Touren haengen
     * dann Beitraege, Tracks und Fotos; alles auf einmal im Speicher zu halten
     * sprengt dessen Grenze.
     *
     * @param array<Ride>          $rideList
     * @param array<string, mixed> $context
     */
    private function createChunkedResponse(array $rideList, RideRepository $rideRepository, array $context): JsonResponse
    {
        $entityManager = $this->managerRegistry->getManager();
        $ids = array_map(static fn (Ride $ride): ?int => $ride->getId(), $rideList);
        $parts = [];
        unset($rideList);

        foreach (array_chunk($ids, self::EXTENDED_CHUNK_SIZE) as $chunk) {
            $entityManager->clear();

            $position = array_flip($chunk);
            $rides = $rideRepository->findBy(['id' => $chunk]);
            usort($rides, static fn (Ride $a, Ride $b): int => $position[$a->getId()] <=> $position[$b->getId()]);
            $rideRepository->prefetchExtendedListAssociations($rides, true);

            if ([] !== $rides) {
                $parts[] = substr($this->serializer->serialize($rides, 'json', $context), 1, -1);
            }
        }

        return new JsonResponse('[' . implode(',', $parts) . ']', json: true);
    }

    /**
     * Creates a new ride.
     */
    #[Route(path: '/api/{citySlug}/{rideIdentifier}', name: 'caldera_criticalmass_rest_ride_create', methods: ['PUT'], priority: 170)]
    #[OA\Tag(name: 'Ride')]
    #[OA\Parameter(name: 'citySlug', in: 'path', description: 'Slug of the city to assign the new created ride to', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'rideIdentifier', in: 'path', description: 'Identifier of the ride to be created', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(description: 'JSON representation of ride', required: true, content: new OA\JsonContent(type: 'object'))]
    #[OA\Response(response: 200, description: 'Returned when successful')]
    #[ApiAccess(ApiScope::RideWrite)]
    public function createRideAction(Request $request, City $city, ValidatorInterface $validator, CreationLimit $creationLimit): JsonResponse
    {
        $this->denyRideServiceFields($request);

        /** @var Ride $ride */
        $ride = $this->deserializeRequest($request, Ride::class);

        $ride->setCity($city);

        $rideIdentifier = $request->attributes->getString('rideIdentifier');

        if (null !== $dateTime = RideIdentifier::date($rideIdentifier)) {
            if (!$ride->getDateTime()) {
                $ride->setDateTime($dateTime);
            }
        } else {
            // Wie auf der Webseite: Einen eigenen Slug vergibt nur die Administration.
            if (null !== $this->apiTokenUser()) {
                throw new AccessDeniedHttpException('API tokens create rides by date, not by slug.');
            }

            if (!$ride->hasSlug()) {
                $ride->setSlug($rideIdentifier);
            }
        }

        $constraintViolationList = $validator->validate($ride, null, ['Default', Ride::ESTIMATE_VALIDATION_GROUP]);

        $errorList = [];

        /** @var ConstraintViolation $constraintViolation */
        foreach ($constraintViolationList as $constraintViolation) {
            $errorList[$constraintViolation->getPropertyPath()] = $constraintViolation->getMessage();
        }

        if (0 < count($errorList)) {
            return $this->createErrors(JsonResponse::HTTP_BAD_REQUEST, $errorList);
        }

        if (null !== $user = $this->apiTokenUser()) {
            $ride->setUser($user);
        }

        $creationLimit->denyIfExhausted($ride);

        $manager = $this->managerRegistry->getManager();
        $manager->persist($ride);
        $manager->flush();

        return $this->createStandardResponse($ride, ['groups' => ['ride-list']]);
    }

    /**
     * Updates a ride.
     */
    #[Route(path: '/api/{citySlug}/{rideIdentifier}', name: 'caldera_criticalmass_rest_ride_update', methods: ['POST'], priority: 170)]
    #[OA\Tag(name: 'Ride')]
    #[OA\Parameter(name: 'citySlug', in: 'path', description: 'Slug of the city to assign the updated ride to', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'rideIdentifier', in: 'path', description: 'Identifier of the ride to be updated', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(description: 'JSON representation of ride', required: true, content: new OA\JsonContent(type: 'object'))]
    #[OA\Response(response: 200, description: 'Returned when successful')]
    #[ApiAccess(ApiScope::RideWrite)]
    public function updateRideAction(Request $request, Ride $ride, ValidatorInterface $validator, RideChangeLimit $rideChangeLimit): JsonResponse
    {
        $this->denyRideServiceFields($request);
        $this->deserializeRequestInto($request, $ride);

        $constraintViolationList = $validator->validate($ride, null, ['Default', Ride::ESTIMATE_VALIDATION_GROUP]);

        $errorList = [];

        /** @var ConstraintViolation $constraintViolation */
        foreach ($constraintViolationList as $constraintViolation) {
            $errorList[$constraintViolation->getPropertyPath()] = $constraintViolation->getMessage();
        }

        if (0 < count($errorList)) {
            return $this->createErrors(JsonResponse::HTTP_BAD_REQUEST, $errorList);
        }

        $rideChangeLimit->denyIfExhausted();
        $ride->setUpdatedAt(new \DateTime());

        if (null !== $user = $this->apiTokenUser()) {
            $ride->setUser($user);
        }

        $manager = $this->managerRegistry->getManager();
        $manager->flush();

        return $this->createStandardResponse($ride, ['groups' => ['ride-list']]);
    }

    /**
     * Enables or disables a ride. A disabled ride is kept but hidden (soft delete).
     */
    #[Route(path: '/api/{citySlug}/{rideIdentifier}/enabled', name: 'caldera_criticalmass_rest_ride_set_enabled', methods: ['POST'], priority: 190)]
    #[OA\Tag(name: 'Ride')]
    #[OA\Parameter(name: 'citySlug', in: 'path', description: 'Slug of the city', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'rideIdentifier', in: 'path', description: 'Identifier of the ride', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(description: 'JSON object with an "enabled" boolean', required: true, content: new OA\JsonContent(type: 'object'))]
    #[OA\Response(response: 200, description: 'Returned when successful')]
    #[OA\Response(response: 400, description: 'Returned when the "enabled" flag is missing or not a boolean')]
    #[ApiAccess(ApiScope::RideWrite)]
    public function setRideEnabledAction(Request $request, Ride $ride, LockedChange $lockedChange, RideChangeLimit $rideChangeLimit): JsonResponse
    {
        $payload = json_decode($request->getContent(), true);

        if (!is_array($payload) || !array_key_exists('enabled', $payload) || !is_bool($payload['enabled'])) {
            return $this->createErrors(JsonResponse::HTTP_BAD_REQUEST, ['enabled' => 'A boolean "enabled" flag is required.']);
        }

        $lockedChange->apply($ride, function () use ($ride, $payload, $rideChangeLimit): void {
            // Wie auf der Webseite: Was die Administration oder ein eigener Dienst
            // abgesagt hat, schaltet ein API-Token nicht wieder ein.
            if (null === $this->apiTokenUser()) {
                $ride->setDisabledByModeration(!$payload['enabled']);
            } elseif ($payload['enabled'] && $ride->isDisabledByModeration()) {
                throw new AccessDeniedHttpException('This ride was disabled by an administrator.');
            }

            $rideChangeLimit->denyIfExhausted();
            $ride->setEnabled($payload['enabled']);
            $this->managerRegistry->getManager()->flush();
        });

        return $this->createStandardResponse($ride, ['groups' => ['ride-list']]);
    }

    /**
     * Teilnehmerzahl, Strecke und Dauer rechnet criticalmass.in aus Schaetzungen und
     * Tracks aus, den Slug vergibt die Administration. Der Serializer nimmt beide
     * Schreibweisen an.
     */
    private function denyRideServiceFields(Request $request): void
    {
        $payload = json_decode($request->getContent(), true);

        $this->denyServiceFields(
            \is_array($payload) ? $payload : [],
            'estimated_participants',
            'estimatedParticipants',
            'estimated_distance',
            'estimatedDistance',
            'estimated_duration',
            'estimatedDuration',
            'slug',
        );
    }
}
