<?php declare(strict_types=1);

namespace App\Controller\Api;

use App\Criticalmass\SocialNetwork\NetworkManager\NetworkManagerInterface;
use App\Criticalmass\Util\PageNumber;
use App\Security\ApiToken\ApiAccess;
use App\Security\ApiToken\ApiScope;
use App\Security\ApiToken\ApiTokenAuthenticator;
use App\Security\ServiceToken\ServiceToken;
use App\Entity\ApiToken;
use App\Criticalmass\SocialNetwork\FeedsApi\FeedsApiClientInterface;
use App\Criticalmass\SocialNetwork\FeedsApi\FeedsProfileReleaser;
use App\Entity\City;
use App\Entity\SocialNetworkProfile;
use OpenApi\Attributes as OA;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Validator\ValidatorInterface;

class SocialNetworkProfileController extends BaseController
{
    /** Wer schreibt, hat sich ausgewiesen und sieht auch den Abrufstatus. */
    private const array WRITE_GROUPS = ['socialnetwork-profile', SocialNetworkProfile::INTERNAL_GROUP];

    /**
     * Search for social network profiles with pagination.
     *
     * You can filter the results by providing optional query parameters.
     */
    #[Route(path: '/api/socialnetwork-profiles', name: 'caldera_criticalmass_rest_socialnetwork_profiles_list', methods: ['GET'], priority: 200)]
    #[ApiAccess(ApiScope::SocialNetworkRead)]
    #[OA\Tag(name: 'Social Network Profile')]
    #[OA\Parameter(name: 'networkIdentifier', in: 'query', description: 'Filter by social network identifier (e.g. twitter, facebook, instagram)', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'autoFetch', in: 'query', description: 'Filter by auto-fetch setting', schema: new OA\Schema(type: 'boolean'))]
    #[OA\Parameter(name: 'entities', in: 'query', description: 'Comma-separated list of entity class names to filter by', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'page', in: 'query', description: 'Page number (0-based)', schema: new OA\Schema(type: 'integer', default: 0))]
    #[OA\Parameter(name: 'size', in: 'query', description: 'Number of items per page (max 1000)', schema: new OA\Schema(type: 'integer', default: 100))]
    #[OA\Response(response: 200, description: 'Returned when successful')]
    public function listSocialNetworkProfilesAction(Request $request, ServiceToken $serviceToken, ?City $city = null): JsonResponse
    {
        $networkIdentifier = $request->query->get('networkIdentifier');
        $autoFetch = (bool)$request->query->get('autoFetch');
        $page = min(PageNumber::MAX, max(0, $request->query->getInt('page', 0)));
        $size = min(1000, max(1, $request->query->getInt('size', 100)));

        if ($entities = $request->query->get('entities')) {
            $entityClassNames = explode(',', $entities);
        } else {
            $entityClassNames = [];
        }

        /** @var \App\Repository\SocialNetworkProfileRepository $repository */
        $repository = $this->managerRegistry->getRepository(SocialNetworkProfile::class);
        $paginatedResult = $repository->findPaginatedByProperties($page, $size, $networkIdentifier, $autoFetch, $city, $entityClassNames);

        return $this->createPaginatedResponse($paginatedResult, ['groups' => $this->readGroups($request, $serviceToken)]);
    }

    /**
     * Retrieve a list of social network profiles assigned to a city.
     */
    #[Route(path: '/api/{citySlug}/socialnetwork-profiles', name: 'caldera_criticalmass_rest_socialnetwork_profiles_citylist', methods: ['GET'], priority: 190)]
    #[ApiAccess(ApiScope::SocialNetworkRead)]
    #[OA\Tag(name: 'Social Network Profile')]
    #[OA\Parameter(name: 'citySlug', in: 'path', description: 'Slug of the city', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 200, description: 'Returned when successful')]
    public function listSocialNetworkProfilesCityAction(Request $request, ServiceToken $serviceToken, City $city): JsonResponse
    {
        $profileList = $this->managerRegistry->getRepository(SocialNetworkProfile::class)->findByCity($city);

        return $this->createStandardResponse($profileList, ['groups' => $this->readGroups($request, $serviceToken)]);
    }

    /**
     * Update properties of a social network profile.
     */
    #[Route(path: '/api/{citySlug}/socialnetwork-profiles/{id}', requirements: ['id' => '\d+'], name: 'caldera_criticalmass_rest_socialnetwork_profiles_update', methods: ['POST'], priority: 190)]
    #[OA\Tag(name: 'Social Network Profile')]
    #[OA\Parameter(name: 'citySlug', in: 'path', description: 'Slug of the city', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'id', in: 'path', description: 'Id of the social network profile to update', required: true, schema: new OA\Schema(type: 'integer'))]
    #[OA\RequestBody(description: 'JSON representation of the profile properties to update', required: true, content: new OA\JsonContent(type: 'object'))]
    #[OA\Response(response: 200, description: 'Returned when successful')]
    #[ApiAccess(ApiScope::SocialNetworkWrite)]
    public function updateSocialNetworkProfileAction(
        Request $request,
        SocialNetworkProfile $socialNetworkProfile,
        NetworkManagerInterface $networkManager,
        ValidatorInterface $validator,
    ): Response {
        $this->denyForeignProfile($socialNetworkProfile);
        $this->deserializeRequestInto($request, $socialNetworkProfile);

        if (null !== $this->apiTokenUser() && !$networkManager->hasNetwork((string) $socialNetworkProfile->getNetwork())) {
            return $this->createErrors(JsonResponse::HTTP_BAD_REQUEST, ['network' => 'Unknown network.']);
        }

        if (0 < count($violations = $validator->validate($socialNetworkProfile))) {
            return $this->createErrors(JsonResponse::HTTP_BAD_REQUEST, [$violations[0]->getPropertyPath() => $violations[0]->getMessage()]);
        }

        $this->managerRegistry->getManager()->flush();

        return $this->createStandardResponse($socialNetworkProfile, ['groups' => self::WRITE_GROUPS]);
    }

    /**
     * Create a new social network profile and assign it to the provided city.
     */
    #[Route(path: '/api/{citySlug}/socialnetwork-profiles', name: 'caldera_criticalmass_rest_socialnetwork_profiles_create', methods: ['PUT'], priority: 190)]
    #[OA\Tag(name: 'Social Network Profile')]
    #[OA\Parameter(name: 'citySlug', in: 'path', description: 'Slug of the city', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(description: 'JSON representation of the social network profile to create', required: true, content: new OA\JsonContent(type: 'object'))]
    #[OA\Response(response: 200, description: 'Returned when successfully created')]
    #[ApiAccess(ApiScope::SocialNetworkWrite)]
    public function createSocialNetworkProfileAction(
        Request $request,
        City $city,
        FeedsApiClientInterface $feedsApiClient,
        LoggerInterface $logger,
        ValidatorInterface $validator,
        NetworkManagerInterface $networkManager,
    ): JsonResponse {
        $newSocialNetworkProfile = $this->deserializeRequest($request, SocialNetworkProfile::class);

        $newSocialNetworkProfile
            ->setCity($city)
            ->setCreatedBy($this->apiTokenUser())
            ->setCreatedAt(new \DateTime());

        if (null !== $this->apiTokenUser() && !$networkManager->hasNetwork((string) $newSocialNetworkProfile->getNetwork())) {
            return $this->createErrors(JsonResponse::HTTP_BAD_REQUEST, ['network' => 'Unknown network.']);
        }

        $errors = $validator->validate($newSocialNetworkProfile);

        if (count($errors) > 0) {
            $errorMessages = [];
            foreach ($errors as $error) {
                $errorMessages[] = $error->getPropertyPath() . ': ' . $error->getMessage();
            }

            return new JsonResponse(['errors' => $errorMessages], Response::HTTP_BAD_REQUEST);
        }

        $manager = $this->managerRegistry->getManager();
        $manager->persist($newSocialNetworkProfile);
        $manager->flush();

        $feedsSynced = false;

        if ($newSocialNetworkProfile->getIdentifier() && $newSocialNetworkProfile->getNetwork()) {
            try {
                $feedsProfile = $feedsApiClient->createProfile(
                    $newSocialNetworkProfile->getIdentifier(),
                    $newSocialNetworkProfile->getNetwork(),
                );

                $newSocialNetworkProfile->setFeedsProfileId($feedsProfile->getId());
                $manager->flush();
                $feedsSynced = true;

                $logger->info('Created Feeds API profile {feedsId} for {network} "{identifier}" (city {city})', [
                    'feedsId' => $feedsProfile->getId(),
                    'network' => $newSocialNetworkProfile->getNetwork(),
                    'identifier' => $newSocialNetworkProfile->getIdentifier(),
                    'city' => $city->getSlug(),
                ]);
            } catch (\Throwable $e) {
                // Best-effort enrichment, but it must not fail silently: the profile is
                // created locally while the feed is NOT registered at feeds.maltehuebner.dev.
                $logger->error('Failed to create profile in Feeds API for {network} "{identifier}" (city {city}): {error}', [
                    'network' => $newSocialNetworkProfile->getNetwork(),
                    'identifier' => $newSocialNetworkProfile->getIdentifier(),
                    'city' => $city->getSlug(),
                    'error' => $e->getMessage(),
                    'exception' => $e,
                ]);
            }
        }

        // Surface the feeds-sync outcome so a failed enrichment is not mistaken for a
        // fully successful create (feeds_profile_id is null when sync failed).
        return $this->createStandardResponse(
            $newSocialNetworkProfile,
            ['groups' => self::WRITE_GROUPS],
            headerList: ['X-Feeds-Sync' => $feedsSynced ? 'ok' : 'failed'],
        );
    }

    /**
     * Deletes a social network profile.
     */
    #[Route(path: '/api/{citySlug}/socialnetwork-profiles/{id}', name: 'caldera_criticalmass_rest_socialnetwork_profiles_delete', requirements: ['id' => '\d+'], methods: ['DELETE'], priority: 190)]
    #[OA\Tag(name: 'Social Network Profile')]
    #[OA\Parameter(name: 'citySlug', in: 'path', description: 'Slug of the city', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'id', in: 'path', description: 'Id of the social network profile to delete', required: true, schema: new OA\Schema(type: 'integer'))]
    #[OA\Response(response: 200, description: 'Returned when successfully deleted')]
    #[ApiAccess(ApiScope::SocialNetworkWrite)]
    public function deleteSocialNetworkProfileAction(
        SocialNetworkProfile $socialNetworkProfile,
        FeedsProfileReleaser $feedsProfileReleaser,
    ): JsonResponse {
        $this->denyForeignProfile($socialNetworkProfile);

        // Wie auf der Webseite: Ein Token schaltet das Profil ab, geloescht wird es nicht.
        // Bei feeds geloest wird nur, wenn kein anderes aktives Profil dieselbe
        // Feeds-ID traegt.
        if (null !== $this->apiTokenUser()) {
            $feedsProfileId = $socialNetworkProfile->getFeedsProfileId();
            $socialNetworkProfile->setEnabled(false)->setFeedsProfileId(null);

            if (null !== $feedsProfileId) {
                $feedsProfileReleaser->release($feedsProfileId, $socialNetworkProfile);
            }
            $this->managerRegistry->getManager()->flush();

            return new JsonResponse(['status' => 'ok', 'disabledProfileId' => $socialNetworkProfile->getId()]);
        }

        $id = $socialNetworkProfile->getId();
        $manager = $this->managerRegistry->getManager();

        $manager->remove($socialNetworkProfile);
        $manager->flush();

        return new JsonResponse(['status' => 'ok', 'deletedProfileId' => $id]);
    }

    /**
     * Profile einer Stadt oder Tour pflegen alle, das eines Kontos nur dieses selbst.
     */
    private function denyForeignProfile(SocialNetworkProfile $socialNetworkProfile): void
    {
        if (null !== $socialNetworkProfile->getUser()) {
            $this->denyForeignObject($socialNetworkProfile->getUser());
        }
    }

    /**
     * Abrufstatus, Abruffehler und Feeds-ID bekommen nur die eigenen Dienste
     * (X-Criticalmass-Token) und API-Tokens mit socialnetwork:read. Anonyme
     * Leser sehen sie nicht, auch solange die Lesesperre aus ist (F3).
     *
     * @return list<string>
     */
    private function readGroups(Request $request, ServiceToken $serviceToken): array
    {
        $apiToken = $request->attributes->get(ApiTokenAuthenticator::REQUEST_ATTRIBUTE);

        if ($serviceToken->istGueltig($request) || ($apiToken instanceof ApiToken && $apiToken->allows(ApiScope::SocialNetworkRead))) {
            return self::WRITE_GROUPS;
        }

        return ['socialnetwork-profile'];
    }
}
