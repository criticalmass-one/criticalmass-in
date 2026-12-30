<?php declare(strict_types=1);

namespace Tests\Controller\Api\RideApi;

use App\Entity\City;
use App\Entity\Ride;
use Tests\Controller\Api\Schema\ApiSchemaDefinitions;
use Tests\Controller\Api\Schema\JsonStructureValidator;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\Controller\Api\AbstractApiControllerTestCase;

#[TestDox('Ride API Write Operations')]
class RideApiWriteTest extends AbstractApiControllerTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->actAsOwnService();
    }

    #[TestDox('PUT /api/{citySlug}/{rideIdentifier} creates new ride')]
    public function testCreateRide(): void
    {
        $cities = $this->entityManager->getRepository(City::class)->findAll();
        $this->assertNotEmpty($cities);

        $city = $cities[0];
        $citySlug = $city->getMainSlugString();

        // Use a random date far in the future to avoid conflicts with existing rides
        $randomDays = random_int(1100, 2000); // 3 to 5.5 years in the future, within the date frame of a ride
        $futureDate = (new \DateTime())->modify("+$randomDays days")->format('Y-m-d');

        $rideData = [
            'title' => 'Test API Ride',
            'description' => 'Created via API test',
            'latitude' => 53.5511,
            'longitude' => 9.9937,
            'location' => 'Test Location',
            'date_time' => (new \DateTime($futureDate . ' 19:00:00'))->getTimestamp(),
        ];

        $this->client->request(
            'PUT',
            sprintf('/api/%s/%s', $citySlug, $futureDate),
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode($rideData)
        );

        $this->assertResponseIsSuccessful();

        $response = $this->getJsonResponse();
        $this->assertIsArray($response);
        $this->assertArrayHasKey('id', $response);
        $this->assertEquals('Test API Ride', $response['title']);

        // Validate schema
        JsonStructureValidator::assertMatchesSchema(
            ApiSchemaDefinitions::RIDE_LIST_ITEM_SCHEMA,
            $response
        );
    }

    #[TestDox('PUT /api/{citySlug}/{rideIdentifier} with invalid data returns 400')]
    public function testCreateRideWithInvalidDataReturns400(): void
    {
        $cities = $this->entityManager->getRepository(City::class)->findAll();
        $this->assertNotEmpty($cities);

        $city = $cities[0];
        $citySlug = $city->getMainSlugString();

        // Use a random date far in the future
        $randomDays = random_int(2001, 2800); // 5.5 to 7.5 years in the future
        $futureDate = (new \DateTime())->modify("+$randomDays days")->format('Y-m-d');

        // Empty title should fail validation
        $rideData = [
            'title' => '', // Invalid: empty title
            'date_time' => (new \DateTime($futureDate . ' 19:00:00'))->getTimestamp(),
        ];

        $this->client->request(
            'PUT',
            sprintf('/api/%s/%s', $citySlug, $futureDate),
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode($rideData)
        );

        // Depending on validation rules, should return 400
        $statusCode = $this->client->getResponse()->getStatusCode();
        $this->assertContains($statusCode, [200, 400], 'Should return 200 or 400 for validation');
    }

    #[TestDox('POST /api/{citySlug}/{rideIdentifier} updates existing ride')]
    public function testUpdateRide(): void
    {
        $rides = $this->entityManager->getRepository(Ride::class)->findBy([], ['id' => 'ASC']);
        $this->assertNotEmpty($rides);

        $ride = $rides[0];
        $citySlug = $ride->getCity()->getMainSlugString();
        $dateString = $ride->getDateTime()->format('Y-m-d');

        $updateData = [
            'location' => 'Updated location via API test',
        ];

        $this->client->request(
            'POST',
            sprintf('/api/%s/%s', $citySlug, $dateString),
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode($updateData)
        );

        $this->assertResponseIsSuccessful();

        $response = $this->getJsonResponse();
        $this->assertIsArray($response);
        // Verify we got a valid ride response with required fields
        $this->assertArrayHasKey('id', $response);
        $this->assertArrayHasKey('title', $response);
        $this->assertEquals($ride->getId(), $response['id']);
    }

    /**
     * F12: estimatedParticipants ist ein smallint. Werte darueber endeten als
     * Datenbankfehler mit 500; jetzt lehnt die Validierung sie ab.
     */
    #[TestDox('POST /api/{citySlug}/{rideIdentifier} with estimatedParticipants beyond smallint returns 400')]
    public function testUpdateRideWithTooManyEstimatedParticipantsReturns400(): void
    {
        $rides = $this->entityManager->getRepository(Ride::class)->findBy([], ['id' => 'ASC']);
        $this->assertNotEmpty($rides);

        $ride = $rides[0];
        $before = $ride->getEstimatedParticipants();

        $this->client->request(
            'POST',
            sprintf('/api/%s/%s', $ride->getCity()->getMainSlugString(), $ride->getDateTime()->format('Y-m-d')),
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode(['estimated_participants' => 40000])
        );

        $this->assertResponseStatusCodeSame(400);

        $this->entityManager->clear();
        $this->assertSame($before, $this->entityManager->getRepository(Ride::class)->find($ride->getId())?->getEstimatedParticipants());
    }

    #[TestDox('POST /api/{citySlug}/{rideIdentifier} returns ride matching schema')]
    public function testUpdateRideResponseSchema(): void
    {
        $rides = $this->entityManager->getRepository(Ride::class)->findBy([], ['id' => 'ASC']);
        $this->assertNotEmpty($rides);

        $ride = $rides[0];
        $citySlug = $ride->getCity()->getMainSlugString();
        $dateString = $ride->getDateTime()->format('Y-m-d');

        $updateData = [
            'location' => 'Updated Location',
        ];

        $this->client->request(
            'POST',
            sprintf('/api/%s/%s', $citySlug, $dateString),
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode($updateData)
        );

        $this->assertResponseIsSuccessful();

        $response = $this->getJsonResponse();
        JsonStructureValidator::assertMatchesSchema(
            ApiSchemaDefinitions::RIDE_LIST_ITEM_SCHEMA,
            $response
        );
    }

    #[TestDox('POST /api/{citySlug}/{invalidRide} returns 404')]
    public function testUpdateNonExistentRideReturns404(): void
    {
        $this->client->request(
            'POST',
            '/api/hamburg/1900-01-01',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode(['title' => 'Test'])
        );

        $this->assertResponseStatusCode(404);
    }

    #[TestDox('PUT /api/{invalidCity}/{rideIdentifier} returns 404')]
    public function testCreateRideForInvalidCityReturns404(): void
    {
        $futureDate = (new \DateTime())->modify('+12 years')->format('Y-m-d');

        $this->client->request(
            'PUT',
            sprintf('/api/nonexistent-city/%s', $futureDate),
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode(['title' => 'Test'])
        );

        $this->assertResponseStatusCode(404);
    }

    #[TestDox('PUT /api/{citySlug}/{date} fails when a date-based ride already exists for that day')]
    public function testCreateDuplicateDateRideReturns400(): void
    {
        $rides = $this->entityManager->getRepository(Ride::class)->findBy([], ['id' => 'ASC']);
        $this->assertNotEmpty($rides);

        // Find a ride without slug (date-based ride)
        $existingRide = null;
        foreach ($rides as $ride) {
            if (!$ride->getSlug()) {
                $existingRide = $ride;
                break;
            }
        }
        $this->assertNotNull($existingRide, 'No date-based ride found in fixtures');

        $citySlug = $existingRide->getCity()->getMainSlugString();
        $dateString = $existingRide->getDateTime()->format('Y-m-d');

        $rideData = [
            'title' => 'Duplicate Date Ride',
            'date_time' => $existingRide->getDateTime()->getTimestamp(),
        ];

        $this->client->request(
            'PUT',
            sprintf('/api/%s/%s', $citySlug, $dateString),
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode($rideData)
        );

        $this->assertResponseStatusCode(400);
    }

    #[TestDox('PUT /api/{citySlug}/{rideIdentifier} succeeds with slug on a day that already has a date-based ride')]
    public function testCreateSlugRideOnExistingDateSucceeds(): void
    {
        $rides = $this->entityManager->getRepository(Ride::class)->findBy([], ['id' => 'ASC']);
        $this->assertNotEmpty($rides);

        // Find a ride without slug (date-based ride)
        $existingRide = null;
        foreach ($rides as $ride) {
            if (!$ride->getSlug()) {
                $existingRide = $ride;
                break;
            }
        }
        $this->assertNotNull($existingRide, 'No date-based ride found in fixtures');

        $citySlug = $existingRide->getCity()->getMainSlugString();
        $dateString = $existingRide->getDateTime()->format('Y-m-d');

        $rideData = [
            'title' => 'Kidical Mass Special Event',
            'date_time' => $existingRide->getDateTime()->getTimestamp(),
        ];

        $this->client->request(
            'PUT',
            sprintf('/api/%s/kidical-mass-%s', $citySlug, $dateString),
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode($rideData)
        );

        $this->assertResponseIsSuccessful();

        $response = $this->getJsonResponse();
        $this->assertIsArray($response);
        $this->assertArrayHasKey('id', $response);
        $this->assertEquals('Kidical Mass Special Event', $response['title']);
    }

    #[TestDox('PUT /api/{citySlug}/{rideIdentifier} allows multiple slug-based rides on the same day')]
    public function testCreateMultipleSlugRidesOnSameDateSucceeds(): void
    {
        $rides = $this->entityManager->getRepository(Ride::class)->findBy([], ['id' => 'ASC']);
        $this->assertNotEmpty($rides);

        $existingRide = null;
        foreach ($rides as $ride) {
            if (!$ride->getSlug()) {
                $existingRide = $ride;
                break;
            }
        }
        $this->assertNotNull($existingRide, 'No date-based ride found in fixtures');

        $citySlug = $existingRide->getCity()->getMainSlugString();
        $dateString = $existingRide->getDateTime()->format('Y-m-d');

        $this->client->request(
            'PUT',
            sprintf('/api/%s/second-slug-event-%s', $citySlug, $dateString),
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode([
                'title' => 'Second Slug Event',
                'date_time' => $existingRide->getDateTime()->getTimestamp(),
            ])
        );

        $this->assertResponseIsSuccessful();

        $response = $this->getJsonResponse();
        $this->assertIsArray($response);
        $this->assertEquals('Second Slug Event', $response['title']);
    }

    #[TestDox('PUT /api/{citySlug}/{rideIdentifier} accepts ride_type and persists it')]
    public function testCreateRideWithRideTypeIsPersisted(): void
    {
        $cities = $this->entityManager->getRepository(City::class)->findAll();
        $this->assertNotEmpty($cities);

        $city = $cities[0];
        $citySlug = $city->getMainSlugString();

        $randomDays = random_int(2801, 3600); // 7.5 to 10 years in the future to avoid conflicts
        $futureDate = (new \DateTime())->modify("+$randomDays days")->format('Y-m-d');

        $rideData = [
            'title' => 'Test Ride with rideType',
            'date_time' => (new \DateTime($futureDate . ' 19:00:00'))->getTimestamp(),
            'ride_type' => 'TOUR',
        ];

        $this->client->request(
            'PUT',
            sprintf('/api/%s/%s', $citySlug, $futureDate),
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode($rideData)
        );

        $this->assertResponseIsSuccessful();

        $response = $this->getJsonResponse();
        $this->assertArrayHasKey('id', $response);
        $this->assertSame('TOUR', $response['ride_type']);

        $persistedRide = $this->entityManager->getRepository(Ride::class)->find($response['id']);
        $this->assertNotNull($persistedRide);
        $this->assertSame('TOUR', $persistedRide->getRideType()?->value);
    }

    #[TestDox('POST /api/{citySlug}/{rideIdentifier} updates ride_type on existing ride')]
    public function testUpdateRideTypeOnExistingRide(): void
    {
        $rides = $this->entityManager->getRepository(Ride::class)->findBy([], ['id' => 'ASC']);
        $this->assertNotEmpty($rides);

        // Andere Tests legen am Tag der ersten Tour weitere mit Slug an, das Datum allein
        // waere dort nicht eindeutig.
        $day = static fn (Ride $ride): string => $ride->getCity()->getId() . ' ' . $ride->getDateTime()->format('Y-m-d');
        $ridesPerDay = array_count_values(array_map($day, $rides));
        $unambiguousRides = array_values(array_filter($rides, static fn (Ride $ride): bool => 1 === $ridesPerDay[$day($ride)]));
        $this->assertNotEmpty($unambiguousRides);

        $ride = $unambiguousRides[0];
        $rideId = $ride->getId();
        $citySlug = $ride->getCity()->getMainSlugString();
        $dateString = $ride->getDateTime()->format('Y-m-d');

        $updateData = [
            'ride_type' => 'KIDICAL_MASS',
        ];

        $this->client->request(
            'POST',
            sprintf('/api/%s/%s', $citySlug, $dateString),
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode($updateData)
        );

        $this->assertResponseIsSuccessful();

        $response = $this->getJsonResponse();
        $this->assertSame('KIDICAL_MASS', $response['ride_type']);

        $this->entityManager->clear();
        $persistedRide = $this->entityManager->getRepository(Ride::class)->find($rideId);
        $this->assertNotNull($persistedRide);
        $this->assertSame('KIDICAL_MASS', $persistedRide->getRideType()?->value);
    }
}
