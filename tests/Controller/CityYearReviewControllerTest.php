<?php declare(strict_types=1);

namespace Tests\Controller;

use App\DataFixtures\RideFixtures;
use App\Entity\City;
use App\Entity\Ride;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

class CityYearReviewControllerTest extends AbstractControllerTestCase
{
    private function doctrine(): ManagerRegistry
    {
        return static::getContainer()->get(ManagerRegistry::class);
    }

    /** Die vergangene Hamburger Fixture-Tour (Moorweide, mit Wetter). */
    private function pastHamburgRide(): Ride
    {
        $city = $this->doctrine()->getRepository(City::class)->findOneBy(['city' => 'Hamburg']);
        $rides = $this->doctrine()->getRepository(Ride::class)->findBy(['city' => $city], ['dateTime' => 'DESC']);
        $now = new \DateTime();

        foreach ($rides as $ride) {
            if ($ride->getDateTime() < $now && $ride->getWeathers()->count() > 0) {
                return $ride;
            }
        }

        self::fail('Die Fixtures brauchen eine vergangene Hamburger Tour mit Wetter (' . RideFixtures::HAMBURG_RIDE_PAST_REFERENCE . ').');
    }

    private function localYear(Ride $ride): int
    {
        return (int) (clone $ride->getDateTime())->setTimezone(new \DateTimeZone($ride->getCity()->getTimezone()))->format('Y');
    }

    private function reviewPath(Ride $ride): string
    {
        return sprintf('/hamburg/jahr/%d', $this->localYear($ride));
    }

    private function answerCriticalMaps(KernelBrowser $client, int $rideId, int $devices, int $meters): void
    {
        $client->disableReboot();

        /** @var MockHttpClient $http */
        $http = static::getContainer()->get('test.criticalmaps_http_client');
        $http->setResponseFactory(static fn () => new JsonMockResponse([
            'citySlug' => 'hamburg',
            'rides' => [[
                'rideId' => $rideId,
                'rideStart' => '2026-01-01T18:00:00Z',
                'confirmed' => true,
                'deviceCount' => $devices,
                'route' => ['polyline' => '_p~iF~ps|U', 'lengthMeters' => $meters, 'startedAt' => null, 'endedAt' => null],
            ]],
        ]));
    }

    public function testTheReviewListsTheYearsRides(): void
    {
        $client = static::createClient();
        $ride = $this->pastHamburgRide();

        $crawler = $client->request('GET', $this->reviewPath($ride));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h4', (string) $this->localYear($ride));
        self::assertSelectorExists(sprintf('#year-review-rides a[href="%s"]', static::getContainer()->get('App\Criticalmass\Router\ObjectRouterInterface')->generate($ride)));

        $month = (int) (clone $ride->getDateTime())->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('n');
        self::assertGreaterThan(0, (int) $crawler->filter(sprintf('#year-review-months [data-month="%d"]', $month))->attr('data-rides'));
    }

    public function testTheWarmestRideComesFromTheEveningTemperature(): void
    {
        $client = static::createClient();
        $ride = $this->pastHamburgRide();

        $crawler = $client->request('GET', $this->reviewPath($ride));

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Wärmste Tour', $crawler->filter('#year-review-highlights')->text());
    }

    /** Ohne Treffpunkt (0/0) stammt das Wetter aus dem Golf von Guinea und darf nirgends auftauchen. */
    public function testWeatherFromNullIslandIsNeitherInTheReviewNorInTheStatistic(): void
    {
        $client = static::createClient();
        $path = $this->reviewPath($this->pastHamburgRide());

        $manager = $this->doctrine()->getManager();
        $city = $manager->getRepository(City::class)->findOneBy(['city' => 'Hamburg']);
        $coordinates = [];

        foreach ($manager->getRepository(Ride::class)->findBy(['city' => $city]) as $ride) {
            $coordinates[$ride->getId()] = [$ride->getLatitude(), $ride->getLongitude()];
        }

        $move = function (array $coordinates): void {
            $manager = $this->doctrine()->getManager();
            $manager->clear();

            foreach ($coordinates as $id => [$latitude, $longitude]) {
                $manager->find(Ride::class, $id)->setLatitude($latitude)->setLongitude($longitude);
            }

            $manager->flush();
            $manager->clear();
        };

        $client->request('GET', '/hamburg/statistic');
        self::assertSelectorExists('.fa-thermometer-half.text-warning');

        try {
            $move(array_map(static fn (): array => [0.0, 0.0], $coordinates));

            $crawler = $client->request('GET', $path);
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString('Wärmste Tour', $crawler->filter('#year-review')->text());

            $client->request('GET', '/hamburg/statistic');
            self::assertResponseIsSuccessful();
            self::assertSelectorNotExists('.fa-thermometer-half.text-warning');
        } finally {
            $move($coordinates);
        }
    }

    public function testCriticalMapsGroupsAreCountedForTheYearsRides(): void
    {
        $client = static::createClient();
        $ride = $this->pastHamburgRide();
        $this->answerCriticalMaps($client, $ride->getId(), 9, 18400);

        $crawler = $client->request('GET', $this->reviewPath($ride));

        self::assertResponseIsSuccessful();
        $numbers = $crawler->filter('#year-review-numbers')->text();
        self::assertStringContainsString('Geräte in Critical Maps', $numbers);
        self::assertStringContainsString('18 km', $numbers);
        self::assertStringContainsString('Größte Gruppe in Critical Maps', $crawler->filter('#year-review-highlights')->text());
        self::assertStringContainsString('9 Geräte', $crawler->filter('#year-review-highlights')->text());
    }

    public function testWithoutCriticalMapsTheDeviceNumbersAreHidden(): void
    {
        $client = static::createClient();

        $crawler = $client->request('GET', $this->reviewPath($this->pastHamburgRide()));

        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Geräte in Critical Maps', $crawler->filter('#year-review-numbers')->text());
    }

    public function testACancelledRideIsCountedSeparately(): void
    {
        $client = static::createClient();
        $ride = $this->pastHamburgRide();
        $rideId = $ride->getId();
        $path = $this->reviewPath($ride);

        $setEnabled = function (bool $enabled) use ($rideId): void {
            $manager = $this->doctrine()->getManager();
            $manager->clear();
            $manager->find(Ride::class, $rideId)->setEnabled($enabled);
            $manager->flush();
        };

        try {
            $setEnabled(false);
            $crawler = $client->request('GET', $path);

            self::assertResponseIsSuccessful();
            self::assertStringContainsString('abgesagt', $crawler->filter('#year-review')->text());
            self::assertSelectorNotExists(sprintf('#year-review-rides a[href$="%s"]', $ride->getDateTime()->format('Y-m-d')));
        } finally {
            $setEnabled(true);
        }
    }

    public function testAYearWithoutRidesIsNotFound(): void
    {
        $client = static::createClient();
        $client->request('GET', '/hamburg/jahr/1999');

        self::assertResponseStatusCodeSame(404);
    }

    public function testTheShortcutRedirectsToAYearWithRides(): void
    {
        $client = static::createClient();
        $client->request('GET', '/hamburg/jahr');

        self::assertResponseRedirects();
        self::assertMatchesRegularExpression('#^/hamburg/jahr/\d{4}$#', (string) $client->getResponse()->headers->get('Location'));
    }

    public function testTheShareImageIsAPortraitPng(): void
    {
        $client = static::createClient();
        $client->request('GET', $this->reviewPath($this->pastHamburgRide()) . '.png');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/png');
        $size = getimagesizefromstring((string) $client->getResponse()->getContent());
        self::assertSame([1080, 1350], [$size[0], $size[1]]);
    }

    public function testTheStatisticPageLinksTheReview(): void
    {
        $client = static::createClient();
        $ride = $this->pastHamburgRide();

        $client->request('GET', '/hamburg/statistic');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists(sprintf('#year-review-links a[href="%s"]', $this->reviewPath($ride)));
    }
}
