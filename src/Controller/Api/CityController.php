<?php declare(strict_types=1);

namespace App\Controller\Api;

use App\Criticalmass\DataQuery\ListParameterConverter;
use App\Repository\RegionRepository;
use App\Criticalmass\City\NewCityCheck;
use App\Security\ApiToken\ApiScope;
use App\Security\ApiToken\ApiAccess;
use App\Criticalmass\CitySlug\Handler\CitySlugHandler;
use App\Entity\City;
use App\Entity\CitySlug;
use App\Repository\CityRepository;
use MalteHuebner\DataQueryBundle\DataQueryManager\DataQueryManagerInterface;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

class CityController extends BaseController
{
    /**
     * Get a list of critical mass cities.
     *
     * You may specify your query with the following parameters.
     *
     * <strong>Name</strong>
     *
     * Find a city by it's name with the <code>name</code> parameter.
     *
     * <strong>Regional query parameters</strong>
     *
     * Provide a <code>regionSlug</code> like <code>schleswig-holstein</code> to retrieve only cities of this region.
     *
     * <strong>List length</strong>
     *
     * The length of your results defaults to 10. Use <code>size</code> to request more or less results.
     *
     * <strong>Geo query parameters</strong>
     *
     * <ul>
     * <li>Radius query: Specify <code>centerLatitude</code>, <code>centerLongitude</code> and a <code>radius</code> to retrieve all results within this circle.</li>
     * <li>Bounding Box query: Fetch all cities in the box described by <code>bbNorthLatitude</code>, <code>bbEastLongitude</code> and <code>bbSouthLatitude</code>, <code>bbWestLongitude</code>.
     * </ul>
     *
     * <strong>Order parameters</strong>
     *
     * Sort the resulting list with the parameter <code>orderBy</code> and choose from one of the following properties:
     *
     * <ul>
     * <li><code>id</code></li>
     * <li><code>region</code></li>
     * <li><code>name</code></li>
     * <li><code>title</code></li>
     * <li><code>cityPopulation</code></li>
     * <li><code>latitude</code></li>
     * <li><code>longitude</code></li>
     * <li><code>updatedAt</code></li>
     * <li><code>createdAt</code></li>
     * </ul>
     *
     * Specify the order direction with <code>orderDirection=asc</code> or <code>orderDirection=desc</code>.
     *
     * You may use the <code>distanceOrderDirection</code> parameter in combination with the radius query to sort the result list by the city's distance to the center coord.
     *
     * Apply <code>startValue</code> to deliver a value to start your ordered list with.
     */
    #[Route(path: '/api/city', name: 'caldera_criticalmass_rest_city_list', methods: ['GET'], priority: 200)]
    #[ApiAccess(ApiScope::CityRead)]
    #[OA\Tag(name: 'City')]
    #[OA\Parameter(name: 'name', in: 'query', description: 'Name of the city', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'regionSlug', in: 'query', description: 'Provide a region slug', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'centerLatitude', in: 'query', description: 'Latitude of a coordinate to search cities around in a given radius.', schema: new OA\Schema(type: 'number'))]
    #[OA\Parameter(name: 'centerLongitude', in: 'query', description: 'Longitude of a coordinate to search cities around in a given radius.', schema: new OA\Schema(type: 'number'))]
    #[OA\Parameter(name: 'radius', in: 'query', description: 'Radius to look around for cities.', schema: new OA\Schema(type: 'number'))]
    #[OA\Parameter(name: 'bbEastLongitude', in: 'query', description: 'East longitude of a bounding box to look for cities.', schema: new OA\Schema(type: 'number'))]
    #[OA\Parameter(name: 'bbWestLongitude', in: 'query', description: 'West longitude of a bounding box to look for cities.', schema: new OA\Schema(type: 'number'))]
    #[OA\Parameter(name: 'bbNorthLatitude', in: 'query', description: 'North latitude of a bounding box to look for cities.', schema: new OA\Schema(type: 'number'))]
    #[OA\Parameter(name: 'bbSouthLatitude', in: 'query', description: 'South latitude of a bounding box to look for cities.', schema: new OA\Schema(type: 'number'))]
    #[OA\Parameter(name: 'orderBy', in: 'query', description: 'Choose a property to sort the list by.', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'orderDirection', in: 'query', description: 'Sort ascending or descending.', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'distanceOrderDirection', in: 'query', description: 'Enable distance sorting in combination with radius query.', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'startValue', in: 'query', description: 'Start ordered list with provided value.', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'size', in: 'query', description: 'Length of resulting list. Defaults to 10, at most 2000, with a token granting the scope 10000.', schema: new OA\Schema(type: 'integer'))]
    #[OA\Parameter(name: 'extended', in: 'query', description: 'Set true to retrieve a more detailed list.', schema: new OA\Schema(type: 'boolean'))]
    #[OA\Response(response: 200, description: 'Returned when successful')]
    public function listAction(
        Request $request,
        DataQueryManagerInterface $dataQueryManager,
        CityRepository $cityRepository,
    ): JsonResponse {
        $queryParameterList = ListParameterConverter::convert($request, City::class);
        $cityList = $dataQueryManager->query($queryParameterList, City::class);

        // slugs gehoert zur Gruppe ride-list und wuerde sonst je Stadt einzeln geladen
        $cityRepository->prefetchSlugs($cityList);

        $groups = ['ride-list'];

        if ($request->query->has('extended') && true === $request->query->getBoolean('extended')) {
            $groups[] = 'extended-ride-list';
        }

        $context = ['groups' => $groups];

        return $this->createStandardResponse($cityList, $context);
    }

    /**
     * Retrieve information for a city, which is identified by the parameter <code>citySlug</code>.
     */
    #[Route(path: '/api/{citySlug}', name: 'caldera_criticalmass_rest_city_show', methods: ['GET'], priority: 180, requirements: ['citySlug' => '(?!doc$|doc\.json$)[^/]+'])]
    #[ApiAccess(ApiScope::CityRead)]
    #[OA\Tag(name: 'City')]
    #[OA\Parameter(name: 'citySlug', in: 'path', description: 'Slug of the city', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 200, description: 'Returned when successful')]
    public function showAction(City $city): JsonResponse
    {
        return $this->createStandardResponse($city, ['groups' => City::DETAIL_GROUPS]);
    }

    /**
     * Creates a new city.
     */
    #[Route(path: '/api/{citySlug}', name: 'caldera_criticalmass_rest_city_create', methods: ['PUT'], priority: 170)]
    #[OA\Tag(name: 'City')]
    #[OA\Parameter(name: 'citySlug', in: 'path', description: 'Slug of the city to be created', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(description: 'JSON representation of city', required: true, content: new OA\JsonContent(type: 'object'))]
    #[OA\Response(response: 200, description: 'Returned when successful')]
    #[OA\Response(response: 400, description: 'Returned when the submitted city is invalid')]
    #[OA\Response(response: 409, description: 'Returned when a city with this slug already exists')]
    #[ApiAccess(ApiScope::CityWrite)]
    public function createCityAction(Request $request, string $citySlug, ValidatorInterface $validator, NewCityCheck $newCityCheck): JsonResponse
    {
        if (null !== $newCityCheck->findTakenSlug($citySlug)) {
            return $this->createErrors(JsonResponse::HTTP_CONFLICT, ['slug' => sprintf('A city with slug "%s" already exists.', $citySlug)]);
        }

        /** @var City $city */
        $city = $this->deserializeRequest($request, City::class);
        $payload = json_decode($request->getContent(), true);

        // The entity defaults to Europe/Berlin, so a missing timezone has to be detected here.
        if (!\is_array($payload) || !isset($payload['timezone'])) {
            return $this->createErrors(JsonResponse::HTTP_BAD_REQUEST, ['timezone' => 'The timezone of the city is required, e.g. America/New_York.']);
        }

        if (!$city->getTitle()) {
            $city->setTitle(sprintf('Critical Mass %s', $city->getCity()));
        }

        $city->setCreatedAt(new \DateTime());

        if (null !== $user = $this->apiTokenUser()) {
            $regionSlug = \is_string($payload['region'] ?? null) ? $payload['region'] : '';
            $region = $newCityCheck->findRegion($regionSlug);

            if (null === $region) {
                return $this->createErrors(JsonResponse::HTTP_BAD_REQUEST, ['region' => 'The slug of an existing region is required.']);
            }

            $city->setRegion($region)->setUser($user);
        }

        if (0 < count($violations = $validator->validate($city))) {
            return $this->createErrors(JsonResponse::HTTP_BAD_REQUEST, [$violations[0]->getPropertyPath() => $violations[0]->getMessage()]);
        }

        $citySlugs = CitySlugHandler::createSlugsForCity($city);

        $takenSlug = $newCityCheck->findTakenSlug(...array_map(static fn (CitySlug $slug): string => $slug->getSlug(), array_values($citySlugs)));

        if (null !== $takenSlug) {
            return $this->createErrors(JsonResponse::HTTP_CONFLICT, ['slug' => sprintf('A city with slug "%s" already exists.', $takenSlug)]);
        }

        $manager = $this->managerRegistry->getManager();

        foreach ($citySlugs as $slug) {
            $slug->setCity($city);
            $manager->persist($slug);
        }

        $manager->persist($city);
        $manager->flush();

        return $this->createStandardResponse($city, ['groups' => ['ride-list']]);
    }

    /**
     * Updates an existing city.
     */
    #[Route(path: '/api/{citySlug}', name: 'caldera_criticalmass_rest_city_update', methods: ['POST'], priority: 170, requirements: ['citySlug' => '(?!doc$|doc\.json$)[^/]+'])]
    #[OA\Tag(name: 'City')]
    #[OA\Parameter(name: 'citySlug', in: 'path', description: 'Slug of the city to be updated', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(description: 'JSON representation of city', required: true, content: new OA\JsonContent(type: 'object'))]
    #[OA\Response(response: 200, description: 'Returned when successful')]
    #[OA\Response(response: 400, description: 'Returned when the submitted city is invalid')]
    #[ApiAccess(ApiScope::CityWrite)]
    public function updateCityAction(Request $request, City $city, ValidatorInterface $validator): JsonResponse
    {
        $this->deserializeRequestInto($request, $city);

        $constraintViolationList = $validator->validate($city);

        $errorList = [];

        /** @var ConstraintViolation $constraintViolation */
        foreach ($constraintViolationList as $constraintViolation) {
            $errorList[$constraintViolation->getPropertyPath()] = $constraintViolation->getMessage();
        }

        if (0 < count($errorList)) {
            return $this->createErrors(JsonResponse::HTTP_BAD_REQUEST, $errorList);
        }

        $city->setUpdatedAt(new \DateTime());

        if (null !== $user = $this->apiTokenUser()) {
            $city->setUser($user);
        }

        $this->managerRegistry->getManager()->flush();

        return $this->createStandardResponse($city, ['groups' => ['ride-list']]);
    }

    /**
     * Enables or disables a city. A disabled city is kept but hidden.
     */
    #[Route(path: '/api/{citySlug}/enabled', name: 'caldera_criticalmass_rest_city_set_enabled', methods: ['POST'], priority: 190)]
    #[OA\Tag(name: 'City')]
    #[OA\Parameter(name: 'citySlug', in: 'path', description: 'Slug of the city', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(description: 'JSON object with an "enabled" boolean', required: true, content: new OA\JsonContent(type: 'object'))]
    #[OA\Response(response: 200, description: 'Returned when successful')]
    #[OA\Response(response: 400, description: 'Returned when the "enabled" flag is missing or not a boolean')]
    #[ApiAccess(serviceOnly: true)]
    public function setCityEnabledAction(Request $request, City $city): JsonResponse
    {
        $payload = json_decode($request->getContent(), true);

        if (!is_array($payload) || !array_key_exists('enabled', $payload) || !is_bool($payload['enabled'])) {
            return $this->createErrors(JsonResponse::HTTP_BAD_REQUEST, ['enabled' => 'A boolean "enabled" flag is required.']);
        }

        $city->setEnabled($payload['enabled']);
        $this->managerRegistry->getManager()->flush();

        return $this->createStandardResponse($city, ['groups' => ['ride-list']]);
    }
}
