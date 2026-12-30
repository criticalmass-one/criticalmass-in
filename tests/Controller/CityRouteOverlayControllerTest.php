<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Criticalmass\RouteOverlay\CityRouteOverlayProvider;
use App\Entity\Ride;
use App\Entity\Track;
use App\Enum\PolylineResolution;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

class CityRouteOverlayControllerTest extends AbstractControllerTestCase
{
    /** Die vergangene Hamburger Tour mit zwei sichtbaren Tracks (15,5 und 16,2 km) und einem gelöschten. */
    private function rideWithTracks(): Ride
    {
        $tracks = static::getContainer()->get(ManagerRegistry::class)->getRepository(Track::class)->findBy(['enabled' => true, 'deleted' => false]);

        foreach ($tracks as $track) {
            if ('Hamburg' === $track->getRide()?->getCity()?->getCity()) {
                return $track->getRide();
            }
        }

        self::fail('Die Fixtures brauchen Hamburger Tracks.');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function lines(KernelBrowser $client, string $query = ''): array
    {
        $client->request('GET', '/hamburg/routen/daten' . $query);
        self::assertResponseIsSuccessful();

        return json_decode((string) $client->getResponse()->getContent(), true)['lines'];
    }

    private function answerCriticalMaps(KernelBrowser $client, int $rideId): void
    {
        $client->disableReboot();

        /** @var MockHttpClient $http */
        $http = static::getContainer()->get('test.criticalmaps_http_client');
        $http->setResponseFactory(static fn () => new JsonMockResponse(['rides' => [[
            'rideId' => $rideId,
            'rideStart' => '2026-01-01T18:00:00Z',
            'confirmed' => true,
            'deviceCount' => 5,
            'route' => ['polyline' => 'cm_route_polyline', 'lengthMeters' => 12000],
        ]]]));
    }

    public function testThePageCarriesTheDataUrlAndTheFilter(): void
    {
        $client = static::createClient();
        $client->request('GET', '/hamburg/routen');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#route-overlay-map[data-map--route-overlay-map-url-value="/hamburg/routen/daten?quelle=alle"]');
        self::assertSelectorExists('#route-overlay-filter select[name="jahr"]');
        self::assertSelectorExists('#route-overlay-filter select[name="quelle"]');
    }

    public function testOnlyTheLongestVisibleTrackOfARideIsShown(): void
    {
        $client = static::createClient();
        $ride = $this->rideWithTracks();

        /** @var Track $longest */
        $longest = static::getContainer()->get(ManagerRegistry::class)->getManager()->createQueryBuilder()
            ->select('t')
            ->from(Track::class, 't')
            ->where('t.ride = :ride')
            ->andWhere('t.enabled = true')
            ->andWhere('t.deleted = false')
            ->setParameter('ride', $ride)
            ->orderBy('t.distance', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getSingleResult();

        $lines = array_values(array_filter($this->lines($client), static fn (array $line): bool => $line['rideId'] === $ride->getId()));

        self::assertCount(1, $lines);
        self::assertSame('tracks', $lines[0]['source']);
        self::assertStringEndsWith($ride->getDateTime()->format('Y-m-d'), $lines[0]['url']);
        self::assertSame($longest->getPolylineString(PolylineResolution::COARSE), $lines[0]['polyline']);
    }

    public function testCriticalMapsRoutesAreAddedAndCanBeLeftOut(): void
    {
        $client = static::createClient();
        $ride = $this->rideWithTracks();
        $this->answerCriticalMaps($client, $ride->getId());

        $sources = array_column(array_filter($this->lines($client), static fn (array $line): bool => $line['rideId'] === $ride->getId()), 'source');
        sort($sources);
        self::assertSame(['criticalmaps', 'tracks'], $sources);

        $onlyTracks = array_column($this->lines($client, '?quelle=tracks'), 'source');
        self::assertNotContains('criticalmaps', $onlyTracks);

        $onlyCriticalMaps = $this->lines($client, '?quelle=criticalmaps');
        self::assertSame(['criticalmaps'], array_values(array_unique(array_column($onlyCriticalMaps, 'source'))));
        self::assertSame('cm_route_polyline', $onlyCriticalMaps[0]['polyline']);
    }

    public function testTheYearFilterKeepsOnlyThatYear(): void
    {
        $client = static::createClient();
        $ride = $this->rideWithTracks();
        $year = (int) (clone $ride->getDateTime())->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('Y');

        self::assertContains($ride->getId(), array_column($this->lines($client, '?jahr=' . $year), 'rideId'));
    }

    /** Kein Zwischenspeicher darf die Linien ausliefern, ohne vorher nachzufragen. */
    public function testEveryUseOfTheLinesIsRevalidated(): void
    {
        $client = static::createClient();
        $this->lines($client);

        $response = $client->getResponse();
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-cache'));
        self::assertFalse($response->headers->hasCacheControlDirective('public'));
        self::assertNotNull($response->getEtag());

        $client->request('GET', '/hamburg/routen/daten', server: ['HTTP_IF_NONE_MATCH' => $response->getEtag()]);
        self::assertResponseStatusCodeSame(304);
        self::assertSame('', (string) $client->getResponse()->getContent());

        $client->request('GET', '/hamburg/routen/daten?quelle=criticalmaps', server: ['HTTP_IF_NONE_MATCH' => $response->getEtag()]);
        self::assertResponseStatusCodeSame(200);
    }

    public function testAnUnknownYearIsRejected(): void
    {
        $client = static::createClient();
        $client->request('GET', '/hamburg/routen/daten?jahr=1999');

        self::assertResponseStatusCodeSame(400);
    }

    public function testRoutesOfACancelledRideDisappear(): void
    {
        $client = static::createClient();
        $rideId = $this->rideWithTracks()->getId();
        $doctrine = static::getContainer()->get(ManagerRegistry::class);

        $setEnabled = function (bool $enabled) use ($doctrine, $rideId): void {
            $manager = $doctrine->getManager();
            $manager->clear();
            $manager->find(Ride::class, $rideId)->setEnabled($enabled);
            $manager->flush();
        };

        try {
            $setEnabled(false);
            self::assertNotContains($rideId, array_column($this->lines($client), 'rideId'));
        } finally {
            $setEnabled(true);
        }
    }

    public function testTheStatisticPageLinksTheOverlay(): void
    {
        $client = static::createClient();
        $client->request('GET', '/hamburg/statistic');

        self::assertSelectorExists('#route-overlay-link[href="/hamburg/routen"]');
    }

    /**
     * Fund G11: Jeder anonyme Abruf lud alle Tracks der Stadt samt Polylinien.
     * Der zweite Abruf derselben Auswahl kommt aus dem Zwischenspeicher. (Ueber
     * zwei Requests laesst sich das im Test nicht zeigen: der Kernel setzt die
     * Pools zwischen Requests zurueck.)
     */
    public function testARepeatedRequestDoesNotLoadTheTracksAgain(): void
    {
        static::createClient();
        $city = $this->rideWithTracks()->getCity();

        /** @var CityRouteOverlayProvider $provider */
        $provider = static::getContainer()->get(CityRouteOverlayProvider::class);

        $first = $provider->lines($city, null, [CityRouteOverlayProvider::SOURCE_TRACKS]);
        self::assertNotEmpty($first);

        /** @var DebugDataHolder $queries */
        $queries = static::getContainer()->get('doctrine.debug_data_holder');
        $queries->reset();

        self::assertSame($first, $provider->lines($city, null, [CityRouteOverlayProvider::SOURCE_TRACKS]));
        self::assertSame([], array_merge(...array_values($queries->getData())), 'Der zweite Abruf fragt die Datenbank nicht.');

        // Ein anderes Jahr ist ein eigener Eintrag und fragt wieder.
        $provider->lines($city, 2020, [CityRouteOverlayProvider::SOURCE_TRACKS]);
        self::assertNotSame([], array_merge(...array_values($queries->getData())));
    }

    /**
     * Einwand zu #1674: Der Zwischenspeicher wurde bei keiner Track-Aenderung
     * geleert. Ein geloeschter oder deaktivierter Track stand bis zu einer
     * Stunde weiter in der anonymen Overlay-JSON.
     */
    public function testADeletedTrackLeavesTheCachedOverlayRightAway(): void
    {
        static::createClient();
        $ride = $this->rideWithTracks();
        $city = $ride->getCity();
        $doctrine = static::getContainer()->get(ManagerRegistry::class);
        $manager = $doctrine->getManager();

        /** @var CityRouteOverlayProvider $provider */
        $provider = static::getContainer()->get(CityRouteOverlayProvider::class);
        $sources = [CityRouteOverlayProvider::SOURCE_TRACKS];

        $hidden = [];

        try {
            // Alle sichtbaren Tracks der Tour ausblenden; der erste Abruf liegt schon im Speicher.
            self::assertContains($ride->getId(), array_column($provider->lines($city, null, $sources), 'rideId'));

            foreach ($manager->getRepository(Track::class)->findBy(['ride' => $ride, 'enabled' => true, 'deleted' => false]) as $track) {
                $track->setDeleted(true);
                $hidden[] = $track->getId();
            }

            $manager->flush();

            self::assertNotContains($ride->getId(), array_column($provider->lines($city, null, $sources), 'rideId'));
        } finally {
            foreach ($hidden as $id) {
                $manager->find(Track::class, $id)?->setDeleted(false);
            }

            $manager->flush();
        }

        self::assertContains($ride->getId(), array_column($provider->lines($city, null, $sources), 'rideId'), 'Wieder sichtbar, wieder im Overlay.');
    }

    public function testADisabledTrackLeavesTheCachedOverlayRightAway(): void
    {
        static::createClient();
        $ride = $this->rideWithTracks();
        $city = $ride->getCity();
        $manager = static::getContainer()->get(ManagerRegistry::class)->getManager();

        /** @var CityRouteOverlayProvider $provider */
        $provider = static::getContainer()->get(CityRouteOverlayProvider::class);
        $sources = [CityRouteOverlayProvider::SOURCE_TRACKS];

        $before = $provider->lines($city, null, $sources);
        $line = array_values(array_filter($before, static fn (array $line): bool => $line['rideId'] === $ride->getId()))[0];

        $tracks = $manager->getRepository(Track::class)->findBy(['ride' => $ride, 'enabled' => true, 'deleted' => false]);

        try {
            foreach ($tracks as $track) {
                $track->setEnabled(false);
            }

            $manager->flush();

            self::assertNotContains($line['polyline'], array_column($provider->lines($city, null, $sources), 'polyline'));
        } finally {
            foreach ($tracks as $track) {
                $track->setEnabled(true);
            }

            $manager->flush();
        }
    }
}
