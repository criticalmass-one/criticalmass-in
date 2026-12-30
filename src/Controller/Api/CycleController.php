<?php declare(strict_types=1);

namespace App\Controller\Api;

use App\Criticalmass\Moderation\LockedChange;
use App\Criticalmass\RateLimit\CreationLimit;
use App\Security\ApiToken\ApiScope;
use App\Security\ApiToken\ApiAccess;
use App\Entity\City;
use App\Entity\CityCycle;
use App\Entity\Region;
use App\Entity\Ride;
use App\Repository\CityCycleRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Validator\ValidatorInterface;

class CycleController extends BaseController
{
    /**
     * Returns a list of city cycles.
     */
    #[Route(path: '/api/cycles', name: 'caldera_criticalmass_rest_cycles_list', methods: ['GET'], priority: 200)]
    #[ApiAccess(ApiScope::CycleRead)]
    #[OA\Tag(name: 'Cycles')]
    #[OA\Parameter(name: 'citySlug', in: 'query', description: 'Provide a city slug', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'regionSlug', in: 'query', description: 'Provide a region slug', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'validFrom', in: 'query', description: 'Only retrieve cycles valid after the provided date', schema: new OA\Schema(type: 'string', format: 'date'))]
    #[OA\Parameter(name: 'validUntil', in: 'query', description: 'Only retrieve cycles valid before the provided date', schema: new OA\Schema(type: 'string', format: 'date'))]
    #[OA\Parameter(name: 'validNow', in: 'query', description: 'Only retrieve cycles valid for the current month', schema: new OA\Schema(type: 'boolean'))]
    #[OA\Parameter(name: 'dayOfWeek', in: 'query', description: 'Limit the results to this day of week', schema: new OA\Schema(type: 'integer'))]
    #[OA\Parameter(name: 'weekOfMonth', in: 'query', description: 'Limit the results to this week of month', schema: new OA\Schema(type: 'integer'))]
    #[OA\Response(response: 200, description: 'Returned when successful')]
    public function listAction(
        Request $request,
        ?City $city = null,
        ?Region $region = null
    ): JsonResponse {
        $validNow = $request->query->getBoolean('validNow');
        $dayOfWeek = $request->query->getInt('dayOfWeek');
        $weekOfMonth = $request->query->getInt('weekOfMonth');
        $validFromString = $request->query->getAlnum('validFrom');
        $validUntilString = $request->query->getAlnum('validUntil');

        try {
            $validFrom = $validFromString ? new \DateTime($validFromString) : null;
            $validUntil = $validUntilString ? new \DateTime($validUntilString) : null;
        } catch (\Exception) {
            return new JsonResponse(['error' => 'validFrom/validUntil must be a date (YYYYMMDD).'], Response::HTTP_BAD_REQUEST);
        }

        $cycleList = $this->managerRegistry->getRepository(CityCycle::class)->findForApi($city, $region, $validFrom, $validUntil, $validNow, $dayOfWeek, $weekOfMonth);

        return $this->createStandardResponse($cycleList, ['groups' => CityCycle::API_GROUPS]);
    }

    /**
     * Retrieve a list of cycles assigned to a city.
     */
    #[Route(path: '/api/{citySlug}/cycles', name: 'caldera_criticalmass_rest_cycles_citylist', methods: ['GET'], priority: 190)]
    #[ApiAccess(ApiScope::CycleRead)]
    #[OA\Tag(name: 'Cycles')]
    #[OA\Parameter(name: 'citySlug', in: 'path', description: 'Slug of the city', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 200, description: 'Returned when successful')]
    public function listCyclesCityAction(City $city, CityCycleRepository $cityCycleRepository): JsonResponse
    {
        $cycleList = $cityCycleRepository->findByCity($city);

        return $this->createStandardResponse($cycleList, ['groups' => CityCycle::API_GROUPS]);
    }

    /**
     * Create a new cycle and assign it to the provided city.
     */
    #[Route(path: '/api/{citySlug}/cycles', name: 'caldera_criticalmass_rest_cycles_create', methods: ['PUT'], priority: 190)]
    #[OA\Tag(name: 'Cycles')]
    #[OA\Parameter(name: 'citySlug', in: 'path', description: 'Slug of the city', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(description: 'JSON representation of the cycle to create', required: true, content: new OA\JsonContent(type: 'object'))]
    #[OA\Response(response: 200, description: 'Returned when successfully created')]
    #[ApiAccess(ApiScope::CycleWrite)]
    public function createCycleAction(Request $request, City $city, ValidatorInterface $validator, CreationLimit $creationLimit): JsonResponse
    {
        $newCycle = $this->deserializeRequest($request, CityCycle::class);

        $newCycle
            ->setCity($city)
            ->setCreatedAt(new \DateTime());

        $errors = $validator->validate($newCycle);

        if (count($errors) > 0) {
            $errorMessages = [];
            foreach ($errors as $error) {
                $errorMessages[] = $error->getPropertyPath() . ': ' . $error->getMessage();
            }

            return new JsonResponse(['errors' => $errorMessages], Response::HTTP_BAD_REQUEST);
        }

        if (null !== $user = $this->apiTokenUser()) {
            $newCycle->setUser($user);
        }

        $creationLimit->denyIfExhausted($newCycle);

        $manager = $this->managerRegistry->getManager();
        $manager->persist($newCycle);
        $manager->flush();

        return $this->createStandardResponse($newCycle, ['groups' => CityCycle::API_GROUPS]);
    }

    /**
     * Update an existing cycle.
     */
    #[Route(path: '/api/{citySlug}/cycles/{cycleId}', name: 'caldera_criticalmass_rest_cycles_update', methods: ['POST'], priority: 190)]
    #[OA\Tag(name: 'Cycles')]
    #[OA\Parameter(name: 'citySlug', in: 'path', description: 'Slug of the city', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'cycleId', in: 'path', description: 'Id of the cycle to update', required: true, schema: new OA\Schema(type: 'integer'))]
    #[OA\RequestBody(description: 'JSON representation of the cycle properties to update', required: true, content: new OA\JsonContent(type: 'object'))]
    #[OA\Response(response: 200, description: 'Returned when successfully updated')]
    #[ApiAccess(ApiScope::CycleWrite)]
    public function updateCycleAction(Request $request, City $city, int $cycleId, CityCycleRepository $cityCycleRepository, ValidatorInterface $validator, LockedChange $lockedChange): JsonResponse
    {
        $cycle = $cityCycleRepository->find($cycleId);

        if (!$cycle || $cycle->getCity()->getId() !== $city->getId()) {
            return new JsonResponse(['error' => 'Cycle not found'], Response::HTTP_NOT_FOUND);
        }

        return $lockedChange->apply($cycle, fn (): JsonResponse => $this->updateCycle($request, $cycle, $validator));
    }

    private function updateCycle(Request $request, CityCycle $cycle, ValidatorInterface $validator): JsonResponse
    {
        if (null !== $this->apiTokenUser() && $cycle->isEndedByModeration()) {
            throw new AccessDeniedHttpException('This cycle was ended by an administrator.');
        }

        $previousValidUntil = null === $cycle->getValidUntil() ? null : clone $cycle->getValidUntil();

        $this->deserializeRequestInto($request, $cycle);
        $cycle->setUpdatedAt(new \DateTime());

        $errors = $validator->validate($cycle);

        if (count($errors) > 0) {
            $errorMessages = [];
            foreach ($errors as $error) {
                $errorMessages[] = $error->getPropertyPath() . ': ' . $error->getMessage();
            }

            return new JsonResponse(['errors' => $errorMessages], Response::HTTP_BAD_REQUEST);
        }

        if (null !== $user = $this->apiTokenUser()) {
            if ($cycle->isDisabledByModeration() && !$cycle->hasSameEndAs($previousValidUntil)) {
                throw new AccessDeniedHttpException('The end date of this cycle was set by an administrator.');
            }

            $cycle->setUser($user);
        } else {
            $cycle->recordModeration($previousValidUntil);
        }

        $manager = $this->managerRegistry->getManager();
        $manager->flush();

        return $this->createStandardResponse($cycle, ['groups' => CityCycle::API_GROUPS]);
    }

    /**
     * Deletes a cycle. Rides created from the cycle are kept (detached).
     */
    #[Route(path: '/api/{citySlug}/cycles/{cycleId}', name: 'caldera_criticalmass_rest_cycles_delete', methods: ['DELETE'], priority: 190)]
    #[OA\Tag(name: 'Cycles')]
    #[OA\Parameter(name: 'citySlug', in: 'path', description: 'Slug of the city', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'cycleId', in: 'path', description: 'Id of the cycle to delete', required: true, schema: new OA\Schema(type: 'integer'))]
    #[OA\Response(response: 200, description: 'Returned when successfully deleted')]
    #[OA\Response(response: 404, description: 'Returned when the cycle does not belong to the city')]
    #[ApiAccess(ApiScope::CycleWrite)]
    public function deleteCycleAction(City $city, int $cycleId, CityCycleRepository $cityCycleRepository, LockedChange $lockedChange): JsonResponse
    {
        $cycle = $cityCycleRepository->find($cycleId);

        if (!$cycle || $cycle->getCity()->getId() !== $city->getId()) {
            return new JsonResponse(['error' => 'Cycle not found'], Response::HTTP_NOT_FOUND);
        }

        // Wie auf der Webseite: Ein Token beendet den Zyklus, geloescht wird er nicht.
        if (null !== $this->apiTokenUser()) {
            $lockedChange->apply($cycle, function () use ($cycle): void {
                if ($cycle->isDisabledByModeration()) {
                    throw new AccessDeniedHttpException('The end of this cycle was set by an administrator.');
                }

                $cycle->retire();
                $this->managerRegistry->getManager()->flush();
            });

            return new JsonResponse(['status' => 'ok', 'disabledCycleId' => $cycleId]);
        }

        $manager = $this->managerRegistry->getManager();

        // Detach rides explicitly (null the cycle_id FK) so the association's
        // cascade-remove does not delete them.
        $rides = $manager->getRepository(Ride::class)->findBy(['cycle' => $cycle]);
        foreach ($rides as $ride) {
            $ride->setCycle(null);
        }
        $manager->flush();

        $manager->remove($cycle);
        $manager->flush();

        return new JsonResponse(['status' => 'ok', 'deletedCycleId' => $cycleId]);
    }
}
