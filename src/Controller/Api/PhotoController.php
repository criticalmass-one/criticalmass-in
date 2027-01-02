<?php declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\City;
use App\Criticalmass\Visibility\ContentVisibility;
use App\Criticalmass\DataQuery\Query\OpenPlaceQuery;
use App\Criticalmass\DataQuery\ListParameterConverter;
use App\Criticalmass\Geo\CoordinatePayload;
use App\Criticalmass\Image\HiddenPhoto\PhotoVisibilityChanger;
use App\Criticalmass\Image\PhotoUpdate\LockedPhotoUpdater;
use App\Security\ApiToken\ApiAccess;
use App\Security\ApiToken\ApiScope;
use MalteHuebner\DataQueryBundle\DataQueryManager\DataQueryManagerInterface;
use App\Entity\Photo;
use App\Entity\Ride;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Validator\ValidatorInterface;

class PhotoController extends BaseController
{
    /**
     * Get a list of photos which were uploaded to a specified ride.
     */
    #[Route(path: '/api/{citySlug}/{rideIdentifier}/listPhotos', name: 'caldera_criticalmass_rest_photo_ridelist', methods: ['GET'], priority: 190)]
    #[ApiAccess(ApiScope::PhotoRead)]
    #[OA\Tag(name: 'Photo')]
    #[OA\Parameter(name: 'citySlug', in: 'path', description: 'Provide a city slug', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'rideIdentifier', in: 'path', description: 'Provide a ride identifier', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 200, description: 'Returned when successful')]
    public function listRidePhotosAction(Ride $ride): JsonResponse
    {
        // Fotos einer Tour mit eingeschraenktem Fotozugriff gibt die API nicht
        // heraus, auch nicht mit Token (F27).
        $photoList = $ride->getRestrictedPhotoAccess() ? [] : $this->managerRegistry->getRepository(Photo::class)->findPhotosByRide($ride);

        return $this->createStandardResponse($photoList, ['groups' => ['photo-details']]);
    }

    /**
     * Get a list of photos.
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
     * <li><code>regionSlug</code>: Provide a slug like <code>schleswig-holstein</code> to retrieve only photos from rides in this region.</li>
     * <li><code>citySlug</code>: Limit the resulting list to a city like <code>hamburg</code>, <code>new-york</code> or <code>muenchen</code>.</li>
     * <li><code>rideIdentifier</code>: Reduce the result list for photos uploaded to this specified ride. Must be combined with <code>citySlug</code>.</li>
     * </ul>
     *
     * <strong>Date-related query parameters</strong>
     *
     * <ul>
     * <li><code>year</code>: Retrieve only photos taken in the provided <code>year</code>.</li>
     * <li><code>month</code>: Retrieve only photos of the provided <code>year</code> and <code>month</code>. This will only work in combination with the previous <code>year</code> parameter.</li>
     * <li><code>day</code>: Limit the result list to a <code>day</code>. This parameter must be used with <code>year</code> and <code>month</code>.</li>
     * </ul>
     *
     * <strong>Geo query parameters</strong>
     *
     * <ul>
     * <li>Radius query: Specify <code>centerLatitude</code>, <code>centerLongitude</code> and a <code>radius</code> to retrieve all results within this circle.</li>
     * <li>Bounding Box query: Fetch all photos in the box described by <code>bbNorthLatitude</code>, <code>bbEastLongitude</code> and <code>bbSouthLatitude</code>, <code>bbWestLongitude</code>.
     * </ul>
     *
     * <strong>Order parameters</strong>
     *
     * Sort the resulting list with the parameter <code>orderBy</code> and choose from one of the following properties:
     *
     * <ul>
     * <li><code>id</code></li>
     * <li><code>latitude</code></li>
     * <li><code>longitude</code></li>
     * <li><code>description</code></li>
     * <li><code>creationDateTime</code></li>
     * <li><code>imageSize</code></li>
     * <li><code>location</code></li>
     * <li><code>exifExposure</code></li>
     * <li><code>exifAperture</code></li>
     * <li><code>exifIso</code></li>
     * <li><code>exifFocalLength</code></li>
     * <li><code>exifCamera</code></li>
     * <li><code>exifCreationDate</code></li>
     * </ul>
     *
     * Specify the order direction with <code>orderDirection=asc</code> or <code>orderDirection=desc</code>.
     *
     * You may use the <code>distanceOrderDirection</code> parameter in combination with the radius query to sort the result list by the photos geo position to the center coord.
     *
     * Apply <code>startValue</code> to deliver a value to start your ordered list with.
     */
    #[Route(path: '/api/photo', name: 'caldera_criticalmass_rest_photo_list', methods: ['GET'], priority: 200)]
    #[ApiAccess(ApiScope::PhotoRead)]
    #[OA\Tag(name: 'Photo')]
    #[OA\Parameter(name: 'regionSlug', in: 'query', description: 'Provide a region slug', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'citySlug', in: 'query', description: 'Provide a city slug', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'rideIdentifier', in: 'query', description: 'Provide a ride identifier', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'year', in: 'query', description: 'Limit the result set to this year.', schema: new OA\Schema(type: 'integer'))]
    #[OA\Parameter(name: 'month', in: 'query', description: 'Limit the result set to this month. Must be combined with year.', schema: new OA\Schema(type: 'integer'))]
    #[OA\Parameter(name: 'day', in: 'query', description: 'Limit the result set to this day.', schema: new OA\Schema(type: 'integer'))]
    #[OA\Parameter(name: 'centerLatitude', in: 'query', description: 'Latitude of a coordinate to search photos around in a given radius.', schema: new OA\Schema(type: 'number'))]
    #[OA\Parameter(name: 'centerLongitude', in: 'query', description: 'Longitude of a coordinate to search photos around in a given radius.', schema: new OA\Schema(type: 'number'))]
    #[OA\Parameter(name: 'radius', in: 'query', description: 'Radius to look around for photos.', schema: new OA\Schema(type: 'number'))]
    #[OA\Parameter(name: 'bbEastLongitude', in: 'query', description: 'East longitude of a bounding box to look for photos.', schema: new OA\Schema(type: 'number'))]
    #[OA\Parameter(name: 'bbWestLongitude', in: 'query', description: 'West longitude of a bounding box to look for photos.', schema: new OA\Schema(type: 'number'))]
    #[OA\Parameter(name: 'bbNorthLatitude', in: 'query', description: 'North latitude of a bounding box to look for photos.', schema: new OA\Schema(type: 'number'))]
    #[OA\Parameter(name: 'bbSouthLatitude', in: 'query', description: 'South latitude of a bounding box to look for photos.', schema: new OA\Schema(type: 'number'))]
    #[OA\Parameter(name: 'orderBy', in: 'query', description: 'Choose a property to sort the list by.', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'orderDirection', in: 'query', description: 'Sort ascending or descending.', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'distanceOrderDirection', in: 'query', description: 'Enable distance sorting in combination with radius query.', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'startValue', in: 'query', description: 'Start ordered list with provided value.', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'size', in: 'query', description: 'Length of resulting list. Defaults to 10, at most 500, with a token granting the scope 10000.', schema: new OA\Schema(type: 'integer'))]
    #[OA\Response(response: 200, description: 'Returned when successful')]
    public function listAction(Request $request, DataQueryManagerInterface $dataQueryManager, ?City $city = null): JsonResponse
    {
        $queryParameterList = ListParameterConverter::convert($request, Photo::class);

        // Eine abgeschaltete Stadt loest der CityValueResolver nur fuer die auf, die sie sehen duerfen.
        if (null !== $city && !$city->isEnabled()) {
            $queryParameterList->add(OpenPlaceQuery::PARAMETER, 'true');
        }

        // Fotos aus Touren mit eingeschraenktem Fotozugriff nimmt
        // PublicPhotoQuery schon in der Abfrage heraus (F27), damit `size`
        // und das Blaettern stimmen.
        $photoList = $dataQueryManager->query($queryParameterList, Photo::class);

        return $this->createStandardResponse($photoList, ['groups' => ['photo-details']]);
    }

    /**
     * Retrieve details of a single photo by its id.
     */
    #[Route(path: '/api/photo/{id}', requirements: ['id' => '\d+'], name: 'caldera_criticalmass_rest_photo_show', methods: ['GET'], priority: 200)]
    #[ApiAccess(ApiScope::PhotoRead)]
    #[OA\Tag(name: 'Photo')]
    #[OA\Parameter(name: 'id', in: 'path', description: 'Id of the photo', required: true, schema: new OA\Schema(type: 'integer'))]
    #[OA\Response(response: 200, description: 'Returns photo details or 404 if not found')]
    public function showAction(int $id, ContentVisibility $contentVisibility): JsonResponse
    {
        $photo = $this->managerRegistry->getRepository(Photo::class)->findOneBy([
            'id' => $id,
            'enabled' => true,
            'deleted' => false,
        ]);

        if (!$photo instanceof Photo || !$photo->isReleased() || !$contentVisibility->isAccessible($photo)) {
            throw new NotFoundHttpException('Photo not found');
        }

        return $this->createStandardResponse($photo, ['groups' => ['photo-details']]);
    }

    /**
     * Update properties of a photo.
     */
    #[Route(path: '/api/photo/{id}', name: 'caldera_criticalmass_rest_photo_post', requirements: ['id' => '\d+'], methods: ['POST'], priority: 200)]
    #[OA\Tag(name: 'Photo')]
    #[OA\Parameter(name: 'id', in: 'path', description: 'Id of the photo to update', required: true, schema: new OA\Schema(type: 'integer'))]
    #[OA\RequestBody(description: 'JSON representation of the photo data', required: true, content: new OA\JsonContent(type: 'object'))]
    #[OA\Response(response: 200, description: 'Returned when successful')]
    #[OA\Response(response: 404, description: 'Returned when the photo does not exist')]
    #[ApiAccess(ApiScope::PhotoWrite)]
    public function updatePhotoAction(Request $request, int $id, PhotoVisibilityChanger $visibilityChanger, LockedPhotoUpdater $photoUpdater, ValidatorInterface $validator): JsonResponse
    {
        $photo = $this->managerRegistry->getRepository(Photo::class)->find($id);

        if (!$photo) {
            throw new NotFoundHttpException('Photo not found');
        }

        $this->denyForeignObject($photo->getUser());

        $payload = json_decode($request->getContent(), true);

        if (!is_array($payload)) {
            return $this->createErrors(JsonResponse::HTTP_BAD_REQUEST, ['body' => 'A JSON object is required.']);
        }

        $this->denyServiceFields($payload, 'deleted');

        if ([] !== $errors = CoordinatePayload::errors($payload)) {
            return $this->createErrors(JsonResponse::HTTP_BAD_REQUEST, $errors);
        }

        if (array_key_exists('description', $payload)) {
            $description = null === $payload['description'] ? null : (string) $payload['description'];

            if (0 < count($violations = $validator->validatePropertyValue(Photo::class, 'description', $description))) {
                return $this->createErrors(JsonResponse::HTTP_BAD_REQUEST, ['description' => $violations[0]->getMessage()]);
            }

            $payload['description'] = $description;
        }

        foreach (['enabled', 'deleted'] as $field) {
            if (array_key_exists($field, $payload) && !is_bool($payload[$field])) {
                return $this->createErrors(JsonResponse::HTTP_BAD_REQUEST, [$field => $field . ' must be a boolean.']);
            }
        }

        $photoUpdater->update($photo, function (Photo $photo) use ($payload, $visibilityChanger): void {
            if (array_key_exists('description', $payload)) {
                $photo->setDescription($payload['description']);
            }

            foreach (['enabled', 'deleted'] as $field) {
                if (array_key_exists($field, $payload)) {
                    $this->changeVisibility($visibilityChanger, $photo, $field, $payload[$field]);
                }
            }

            if (array_key_exists('latitude', $payload)) {
                $photo->setLatitude(null === $payload['latitude'] ? null : (float) $payload['latitude']);
            }

            if (array_key_exists('longitude', $payload)) {
                $photo->setLongitude(null === $payload['longitude'] ? null : (float) $payload['longitude']);
            }
        });

        return $this->createStandardResponse($photo, ['groups' => ['photo-details']]);
    }

    /**
     * Deletes a photo (soft delete).
     */
    #[Route(path: '/api/photo/{id}', name: 'caldera_criticalmass_rest_photo_delete', requirements: ['id' => '\d+'], methods: ['DELETE'], priority: 200)]
    #[OA\Tag(name: 'Photo')]
    #[OA\Parameter(name: 'id', in: 'path', description: 'Id of the photo to delete', required: true, schema: new OA\Schema(type: 'integer'))]
    #[OA\Response(response: 200, description: 'Returned when successful')]
    #[OA\Response(response: 404, description: 'Returned when the photo does not exist')]
    #[ApiAccess(ApiScope::PhotoWrite)]
    public function deletePhotoAction(int $id, PhotoVisibilityChanger $visibilityChanger, LockedPhotoUpdater $photoUpdater): JsonResponse
    {
        $photo = $this->managerRegistry->getRepository(Photo::class)->find($id);

        if (!$photo) {
            throw new NotFoundHttpException('Photo not found');
        }

        $this->denyForeignObject($photo->getUser());

        $photoUpdater->update($photo, fn (Photo $photo) => $this->changeVisibility($visibilityChanger, $photo, 'deleted', true));

        return new JsonResponse(['status' => 'ok', 'deletedPhotoId' => $id]);
    }

    /**
     * Ein Nutzer-Token schreibt als Hochladender, ein Dienst-Token als
     * Moderation. Was die Moderation ausgeblendet hat, schaltet ein
     * Nutzer-Token nicht wieder ein (F25).
     */
    private function changeVisibility(PhotoVisibilityChanger $visibilityChanger, Photo $photo, string $field, bool $value): void
    {
        $tokenUser = $this->apiTokenUser();
        $moderator = null === $tokenUser;

        try {
            if ('enabled' === $field) {
                $visibilityChanger->setEnabled($photo, $value, $tokenUser, $moderator);
            } else {
                $visibilityChanger->setDeleted($photo, $value, $tokenUser, $moderator);
            }
        } catch (AccessDeniedException $exception) {
            throw new AccessDeniedHttpException($exception->getMessage(), $exception);
        }
    }
}
