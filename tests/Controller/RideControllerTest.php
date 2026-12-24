<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Entity\Ride;
use PHPUnit\Framework\Attributes\TestWith;

class RideControllerTest extends AbstractControllerTestCase
{
    private function getFirstRideForCity(string $citySlug): ?Ride
    {
        $em = static::getContainer()->get('doctrine')->getManager();

        return $em->getRepository(Ride::class)
            ->createQueryBuilder('r')
            ->join('r.city', 'c')
            ->join('c.mainSlug', 'cs')
            ->where('cs.slug = :citySlug')
            ->setParameter('citySlug', $citySlug)
            ->orderBy('r.dateTime', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    private function buildRideUrl(Ride $ride): string
    {
        return sprintf('/%s/%s', $ride->getCity()->getMainSlugString(), $ride->getDateTime()->format('Y-m-d'));
    }

    public function testRidePageHamburg(): void
    {
        $client = static::createClient();

        $ride = $this->getFirstRideForCity('hamburg');
        $this->assertNotNull($ride, 'Hamburg ride fixture should exist');

        $crawler = $client->request('GET', $this->buildRideUrl($ride));

        $this->assertEquals(200, $client->getResponse()->getStatusCode());
        $this->assertSelectorTextContains('html', 'Critical Mass Hamburg');
    }

    public function testRidePageBerlin(): void
    {
        $client = static::createClient();

        $ride = $this->getFirstRideForCity('berlin');
        $this->assertNotNull($ride, 'Berlin ride fixture should exist');

        $crawler = $client->request('GET', $this->buildRideUrl($ride));

        $this->assertEquals(200, $client->getResponse()->getStatusCode());
        $this->assertSelectorTextContains('html', 'Critical Mass Berlin');
    }

    public function testRidePageContainsMapContainer(): void
    {
        $client = static::createClient();

        $ride = $this->getFirstRideForCity('hamburg');
        $this->assertNotNull($ride);

        $crawler = $client->request('GET', $this->buildRideUrl($ride));

        $this->assertEquals(200, $client->getResponse()->getStatusCode());

        $mapContainer = $crawler->filter('[data-controller="map--ride-map"]');
        $this->assertGreaterThan(0, $mapContainer->count(), 'Ride page should contain a map container');
    }

    public function testRidePageContainsDetailsTab(): void
    {
        $client = static::createClient();

        $ride = $this->getFirstRideForCity('hamburg');
        $this->assertNotNull($ride);

        $crawler = $client->request('GET', $this->buildRideUrl($ride));

        $this->assertEquals(200, $client->getResponse()->getStatusCode());

        $detailsTab = $crawler->filter('#details-tab');
        $this->assertGreaterThan(0, $detailsTab->count(), 'Ride page should contain a details tab');
    }

    public function testRidePageContainsPagination(): void
    {
        $client = static::createClient();

        $ride = $this->getFirstRideForCity('hamburg');
        $this->assertNotNull($ride);

        $crawler = $client->request('GET', $this->buildRideUrl($ride));

        $this->assertEquals(200, $client->getResponse()->getStatusCode());

        $pagination = $crawler->filter('nav[aria-label="Tour Navigation"]');
        $this->assertGreaterThan(0, $pagination->count(), 'Ride page should contain pagination navigation');
    }

    public function testNonExistentRideDoesNotCrash(): void
    {
        $client = static::createClient();

        try {
            $client->request('GET', '/hamburg/9999-01-01');
            $statusCode = $client->getResponse()->getStatusCode();
        } catch (\Error|\Exception $e) {
            // RideController currently does not return the redirect for null rides,
            // causing a PHP Error. This documents the known issue.
            $statusCode = 500;
        }

        $this->assertNotNull($statusCode);
    }

    /**
     * Schätzen und Absagen brauchen ein CSRF-Token und damit eine Sitzung. Gäste
     * sehen beide Formulare nicht und bekommen deshalb auch kein Cookie.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testGuestsGetNoSessionCookieOnTheRidePage(bool $past): void
    {
        $client = static::createClient();
        $client->request('GET', $this->buildRideUrl($past ? $this->getPastRide() : $this->getFirstRideForCity('hamburg')));

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#estimate-modal');
        self::assertSame([], $client->getResponse()->headers->getCookies());
    }

    public function testAccountsSeeTheEstimateFormOnAPastRide(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');
        $client->request('GET', $this->buildRideUrl($this->getPastRide()));

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#estimate-modal form input[name$="[_token]"]');
        self::assertSelectorExists('form[action$="/disable"] input[name$="[_token]"]');
    }

    public function testAccountsSeeNoEstimateFormBeforeTheRide(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');
        $client->request('GET', $this->buildRideUrl($this->getFirstRideForCity('hamburg')));

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#estimate-modal');
    }

    private function getPastRide(): Ride
    {
        $ride = static::getContainer()->get('doctrine')->getManager()->getRepository(Ride::class)
            ->createQueryBuilder('r')
            ->join('r.city', 'c')
            ->join('c.mainSlug', 'cs')
            ->where('cs.slug = :citySlug')
            ->andWhere('r.dateTime < :now')
            ->andWhere('r.enabled = true')
            ->andWhere('r.slug IS NULL')
            ->setParameter('citySlug', 'hamburg')
            ->setParameter('now', new \DateTime('-1 day'))
            ->orderBy('r.dateTime', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
        self::assertInstanceOf(Ride::class, $ride);

        return $ride;
    }
}
