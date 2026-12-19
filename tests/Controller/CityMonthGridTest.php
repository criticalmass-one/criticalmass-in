<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Criticalmass\YearReview\CityMonthGridBuilder;
use App\Entity\City;
use App\Entity\Ride;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

class CityMonthGridTest extends AbstractControllerTestCase
{
    /**
     * @return list<Ride>
     */
    private function enabledHamburgRides(): array
    {
        $doctrine = static::getContainer()->get(ManagerRegistry::class);
        $city = $doctrine->getRepository(City::class)->findOneBy(['city' => 'Hamburg']);

        return $doctrine->getRepository(Ride::class)->findBy(['city' => $city, 'enabled' => true]);
    }

    /**
     * @return array{int, int}
     */
    private function localYearMonth(Ride $ride): array
    {
        $local = (clone $ride->getDateTime())->setTimezone(new \DateTimeZone('Europe/Berlin'));

        return [(int) $local->format('Y'), (int) $local->format('n')];
    }

    public function testEveryRideIsCountedInItsLocalMonth(): void
    {
        $client = static::createClient();
        $rides = $this->enabledHamburgRides();
        $expected = [];

        foreach ($rides as $ride) {
            [$year, $month] = $this->localYearMonth($ride);
            $expected[$year][$month] = ($expected[$year][$month] ?? 0) + 1;
        }

        $crawler = $client->request('GET', '/hamburg/statistic');

        self::assertResponseIsSuccessful();

        foreach ($expected as $year => $months) {
            foreach ($months as $month => $count) {
                $cell = $crawler->filter(sprintf('#month-grid [data-year="%d"][data-month="%d"]', $year, $month));
                self::assertCount(1, $cell);
                self::assertSame((string) $count, $cell->attr('data-value-rides'));
            }
        }

        $total = 0;

        foreach ($crawler->filter('#month-grid [data-month-grid-target="cell"]') as $cell) {
            $total += $cell instanceof \DOMElement ? (int) $cell->getAttribute('data-value-rides') : 0;
        }

        self::assertSame(count($rides), $total);
    }

    public function testCriticalMapsDevicesLandInTheRidesMonth(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $ride = $this->enabledHamburgRides()[0];
        [$year, $month] = $this->localYearMonth($ride);

        /** @var MockHttpClient $http */
        $http = static::getContainer()->get('test.criticalmaps_http_client');
        $http->setResponseFactory(static fn () => new JsonMockResponse(['rides' => [[
            'rideId' => $ride->getId(),
            'rideStart' => '2026-01-01T18:00:00Z',
            'confirmed' => true,
            'deviceCount' => 13,
            'route' => ['polyline' => '_p~iF~ps|U', 'lengthMeters' => 1000],
        ]]]));

        $crawler = $client->request('GET', '/hamburg/statistic');

        self::assertResponseIsSuccessful();
        self::assertSame('13', $crawler->filter(sprintf('#month-grid [data-year="%d"][data-month="%d"]', $year, $month))->attr('data-value-devices'));
        self::assertSelectorExists('#month-grid button[data-metric="devices"]');
    }

    public function testMetricsWithoutDataOfferNoButton(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/hamburg/statistic');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#month-grid button[data-metric="rides"].active');
        self::assertSelectorNotExists('#month-grid button[data-metric="devices"]');
        self::assertSame('0', $crawler->filter('#month-grid')->attr('data-month-grid-max-devices'));
    }

    public function testMaximaAreTakenPerMetric(): void
    {
        $grid = [
            2026 => [1 => ['rides' => 2, 'devices' => 0, 'estimate' => 300, 'photos' => 5, 'tracks' => 1]],
            2025 => [7 => ['rides' => 1, 'devices' => 9, 'estimate' => 100, 'photos' => 40, 'tracks' => 0]],
        ];

        self::assertSame(
            ['rides' => 2, 'devices' => 9, 'estimate' => 300, 'photos' => 40, 'tracks' => 1],
            CityMonthGridBuilder::maxima($grid),
        );
    }
}
