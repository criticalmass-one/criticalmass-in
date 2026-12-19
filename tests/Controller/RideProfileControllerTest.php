<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Criticalmass\Router\ObjectRouterInterface;
use App\Entity\City;
use App\Entity\Ride;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

class RideProfileControllerTest extends AbstractControllerTestCase
{
    private function hamburgRide(bool $past): Ride
    {
        $doctrine = static::getContainer()->get(ManagerRegistry::class);
        $city = $doctrine->getRepository(City::class)->findOneBy(['city' => 'Hamburg']);
        $now = new \DateTime();

        foreach ($doctrine->getRepository(Ride::class)->findBy(['city' => $city, 'enabled' => true], ['dateTime' => $past ? 'DESC' : 'ASC']) as $ride) {
            if (($ride->getDateTime() < $now) === $past) {
                return $ride;
            }
        }

        self::fail('Die Fixtures brauchen vergangene und kommende Hamburger Touren.');
    }

    private function path(Ride $ride, ?string $route = null): string
    {
        return static::getContainer()->get(ObjectRouterInterface::class)->generate($ride, $route);
    }

    public function testThePastRidePageLoadsTheProfileLater(): void
    {
        $client = static::createClient();
        $ride = $this->hamburgRide(true);

        $client->request('GET', $this->path($ride));

        self::assertResponseIsSuccessful();
        self::assertSelectorExists(sprintf('#ride-profile[data-ride-profile-url-value="%s"]', $this->path($ride, 'caldera_criticalmass_ride_profile')));
    }

    public function testAnUpcomingRideHasNoProfile(): void
    {
        $client = static::createClient();
        $client->request('GET', $this->path($this->hamburgRide(false)));

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#ride-profile');
    }

    public function testTheEndpointReportsTheCriticalMapsGroup(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $ride = $this->hamburgRide(true);

        /** @var MockHttpClient $http */
        $http = static::getContainer()->get('test.criticalmaps_http_client');
        $http->setResponseFactory(static fn () => new JsonMockResponse(['rides' => [[
            'rideId' => $ride->getId(),
            'rideStart' => '2026-01-01T18:00:00Z',
            'confirmed' => true,
            'deviceCount' => 6,
            'route' => ['polyline' => 'x', 'lengthMeters' => 9000],
        ]]]));

        $client->request('GET', $this->path($ride, 'caldera_criticalmass_ride_profile'));

        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertSame(['devices' => 6, 'routeKilometers' => 9], $data['criticalMaps']);
        // Ein Profil gibt es nur, wenn ein anderer Test der Suite eine echte GPX-Datei hochgeladen hat.
        if (null !== $data['profile']) {
            self::assertGreaterThan(1, count($data['profile']['points']));
            self::assertGreaterThan(0, $data['profile']['distanceKilometers']);
        }
    }

    public function testACancelledRideHasNoProfile(): void
    {
        $client = static::createClient();
        $ride = $this->hamburgRide(true);
        $rideId = $ride->getId();
        $path = $this->path($ride, 'caldera_criticalmass_ride_profile');
        $doctrine = static::getContainer()->get(ManagerRegistry::class);

        $setEnabled = function (bool $enabled) use ($doctrine, $rideId): void {
            $manager = $doctrine->getManager();
            $manager->clear();
            $manager->find(Ride::class, $rideId)->setEnabled($enabled);
            $manager->flush();
        };

        try {
            $setEnabled(false);
            $client->request('GET', $path);
            self::assertResponseStatusCodeSame(404);
        } finally {
            $setEnabled(true);
        }
    }
}
