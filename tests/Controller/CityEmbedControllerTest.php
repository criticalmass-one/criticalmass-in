<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Criticalmass\Router\ObjectRouterInterface;
use App\Entity\City;
use App\Entity\Ride;
use App\Repository\RideRepository;
use Doctrine\Persistence\ManagerRegistry;

class CityEmbedControllerTest extends AbstractControllerTestCase
{
    private function hamburg(): City
    {
        $city = static::getContainer()->get(ManagerRegistry::class)->getRepository(City::class)->findOneBy(['city' => 'Hamburg']);
        self::assertInstanceOf(City::class, $city);

        return $city;
    }

    private function nextHamburgRide(): Ride
    {
        $ride = static::getContainer()->get(RideRepository::class)->findUpcomingEnabledRidesForCity($this->hamburg(), 1)[0] ?? null;
        self::assertInstanceOf(Ride::class, $ride, 'Die Fixtures brauchen eine kommende Tour in Hamburg.');

        return $ride;
    }

    /**
     * Andere Tests legen weitere Touren an; maßgeblich ist, was die Abfrage gerade liefert.
     *
     * @return list<string>
     */
    private function expectedWidgetLinks(): array
    {
        static::getContainer()->get(ManagerRegistry::class)->getManager()->clear();
        $router = static::getContainer()->get(ObjectRouterInterface::class);

        return array_map(
            static fn (Ride $ride): string => $router->generate($ride),
            static::getContainer()->get(RideRepository::class)->findUpcomingEnabledRidesForCity($this->hamburg(), 3),
        );
    }

    private function localDate(Ride $ride, string $format): string
    {
        return (clone $ride->getDateTime())->setTimezone(new \DateTimeZone($ride->getCity()->getTimezone()))->format($format);
    }

    public function testTheBannerIsAPngOfTheRightSize(): void
    {
        $client = static::createClient();
        $client->request('GET', '/hamburg/termin.png');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/png');
        self::assertStringContainsString('public', (string) $client->getResponse()->headers->get('Cache-Control'));

        $size = getimagesizefromstring((string) $client->getResponse()->getContent());
        self::assertSame([1200, 400], [$size[0], $size[1]]);
    }

    public function testTheSquareImageIsAPngOfTheRightSize(): void
    {
        $client = static::createClient();
        $client->request('GET', '/hamburg/termin.png?format=quadrat');

        self::assertResponseIsSuccessful();
        $size = getimagesizefromstring((string) $client->getResponse()->getContent());
        self::assertSame([1080, 1080], [$size[0], $size[1]]);
    }

    public function testAnUnknownFormatIsNotFound(): void
    {
        $client = static::createClient();
        $client->request('GET', '/hamburg/termin.png?format=riesig');

        self::assertResponseStatusCodeSame(404);
    }

    public function testAnUnchangedImageIsNotSentAgain(): void
    {
        $client = static::createClient();
        $client->request('GET', '/hamburg/termin.png');
        $etag = (string) $client->getResponse()->getEtag();
        self::assertNotSame('', $etag);

        $client->request('GET', '/hamburg/termin.png', server: ['HTTP_IF_NONE_MATCH' => $etag]);

        self::assertResponseStatusCodeSame(304);
    }

    public function testACityWithoutUpcomingRidesStillGetsAnImage(): void
    {
        $client = static::createClient();
        $client->request('GET', '/munich/termin.png');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/png');
    }

    public function testTheWidgetShowsTheNextRideInLocalTime(): void
    {
        $client = static::createClient();
        $ride = $this->nextHamburgRide();

        $crawler = $client->request('GET', '/hamburg/widget');

        self::assertResponseIsSuccessful();
        self::assertSame($this->expectedWidgetLinks(), $crawler->filter('.cm-widget li a')->each(static fn ($link): string => (string) $link->attr('href')));
        self::assertStringContainsString($this->localDate($ride, 'H:i') . ' Uhr', $crawler->filter('.cm-widget li')->first()->text());
        self::assertStringContainsString('Moorweide', $crawler->filter('.cm-widget li')->first()->text());
    }

    public function testOnlyTheWidgetMayBeFramedByOtherSites(): void
    {
        $client = static::createClient();

        $client->request('GET', '/hamburg/widget');
        self::assertResponseNotHasHeader('X-Frame-Options');
        self::assertStringContainsString('frame-ancestors *', (string) $client->getResponse()->headers->get('Content-Security-Policy-Report-Only'));

        $client->request('GET', '/hamburg/einbinden');
        self::assertResponseHeaderSame('X-Frame-Options', 'SAMEORIGIN');
        self::assertStringContainsString("frame-ancestors 'self'", (string) $client->getResponse()->headers->get('Content-Security-Policy-Report-Only'));
    }

    public function testACancelledRideIsLeftOut(): void
    {
        $client = static::createClient();
        $ride = $this->nextHamburgRide();
        $rideId = $ride->getId();
        $ridePath = static::getContainer()->get(ObjectRouterInterface::class)->generate($ride);

        $doctrine = static::getContainer()->get(ManagerRegistry::class);
        $setEnabled = function (bool $enabled) use ($doctrine, $rideId): void {
            $manager = $doctrine->getManager();
            $manager->clear();
            $manager->find(Ride::class, $rideId)->setEnabled($enabled);
            $manager->flush();
        };

        try {
            $setEnabled(false);

            $crawler = $client->request('GET', '/hamburg/widget');

            self::assertResponseIsSuccessful();
            self::assertSelectorNotExists(sprintf('.cm-widget li a[href="%s"]', $ridePath));
            self::assertSame($this->expectedWidgetLinks(), $crawler->filter('.cm-widget li a')->each(static fn ($link): string => (string) $link->attr('href')));
        } finally {
            $setEnabled(true);
        }
    }

    public function testTheEmbedPageOffersAbsoluteSnippets(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/hamburg/einbinden');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#embed-banner img[src$="/hamburg/termin.png?format=banner"]');
        self::assertSelectorExists('#embed-square img[src$="/hamburg/termin.png?format=quadrat"]');
        self::assertSelectorExists('#embed-widget iframe[src$="/hamburg/widget"]');
        self::assertStringStartsWith('http', $crawler->filter('#embed-banner-url')->text());
        self::assertStringContainsString('[img]', $crawler->filter('#embed-banner-bbcode')->text());
    }

    public function testTheCityMenuLinksTheEmbedPage(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $client->request('GET', '/hamburg');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a.dropdown-item[href="/hamburg/einbinden"]');
    }
}
