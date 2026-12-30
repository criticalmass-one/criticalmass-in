<?php declare(strict_types=1);

namespace Tests\Controller\V2;

use App\Criticalmass\Router\ObjectRouterInterface;
use App\Design\DesignChoice;
use App\Entity\City;
use App\Entity\Photo;
use App\Entity\Ride;
use App\Entity\Track;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\BrowserKit\Cookie;
use Tests\Controller\AbstractControllerTestCase;

class RideCityTest extends AbstractControllerTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $_ENV['FEATURE_DESIGN_V2'] = 'true';
    }

    protected function tearDown(): void
    {
        unset($_ENV['FEATURE_DESIGN_V2']);

        parent::tearDown();
    }

    private function client(): KernelBrowser
    {
        $client = static::createClient();
        $client->getCookieJar()->set(new Cookie(DesignChoice::COOKIE, DesignChoice::V2));

        return $client;
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }

    private function path(object $entity, ?string $route = null): string
    {
        /** @var ObjectRouterInterface $router */
        $router = static::getContainer()->get(ObjectRouterInterface::class);

        return $router->generate($entity, $route);
    }

    private function pastRide(): Ride
    {
        $ride = $this->entityManager()->getRepository(Ride::class)->createQueryBuilder('r')
            ->where('r.dateTime < :now')
            ->andWhere('r.enabled = true')
            ->setParameter('now', new \DateTime())
            ->orderBy('r.dateTime', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        self::assertInstanceOf(Ride::class, $ride);

        return $ride;
    }

    private function hamburg(): City
    {
        $city = $this->entityManager()->getRepository(City::class)->findOneBy(['city' => 'Hamburg']);
        self::assertInstanceOf(City::class, $city);

        return $city;
    }

    public function testRidePage(): void
    {
        $client = $this->client();
        $client->request('GET', $this->path($this->pastRide()));

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('body.cm-v2');
        self::assertSelectorExists('.cm-ride-head h1');
        self::assertSelectorExists('[data-controller="map--ride-map"]');
        self::assertSelectorExists('#tracks');
        self::assertSelectorExists('#comments');
        self::assertSelectorNotExists('#estimate-modal');
    }

    public function testRidePageForLoggedInUser(): void
    {
        $client = $this->client();
        $this->loginAs($client, 'cyclist@criticalmass.in');
        $client->request('GET', $this->path($this->pastRide()));

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('body.cm-v2');
        self::assertSelectorExists('#estimate-modal form');
        self::assertSelectorExists('#disable-modal form');
        self::assertSelectorExists('#modal-add-post');

        // Zusagen gehen nur bis 14 Tage nach der Tour (#1705).
        self::assertSelectorNotExists('.cm-ride-head form[action*="participation"]');
        $upcoming = $this->entityManager()->getRepository(Ride::class)->findOneBy(['enabled' => true], ['dateTime' => 'DESC']);
        self::assertTrue($upcoming?->acceptsParticipation());
        $client->request('GET', $this->path($upcoming));
        self::assertSelectorExists('.cm-ride-head form[action*="participation"]');
    }

    public function testCityPages(): void
    {
        $client = $this->client();
        $city = $this->hamburg();

        foreach ([
            'caldera_criticalmass_city_show',
            'caldera_criticalmass_city_listrides',
            'caldera_criticalmass_statistic_city',
            'caldera_criticalmass_city_missingstats',
            'caldera_criticalmass_city_listgalleries',
            'caldera_criticalmass_city_listtracks',
        ] as $route) {
            $client->request('GET', $this->path($city, $route));

            self::assertResponseIsSuccessful($route);
            self::assertSelectorExists('body.cm-v2');
            self::assertSelectorExists('nav.cm-tabs a.is-active');
        }

        $client->request('GET', $this->path($city));
        self::assertSelectorTextContains('h1', (string) $city->getTitle());
    }

    /**
     * The controller only passes "rides" for the new design; main dropped the
     * parameter once because the old template does not read it.
     */
    public function testCityPageListsRecentRides(): void
    {
        $client = $this->client();
        $client->request('GET', $this->path($this->hamburg()));

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('body.cm-v2');
        self::assertSelectorExists('#ride-list-table tbody tr');
        self::assertAnySelectorTextContains('.cm-sect h2', 'Touren');
    }

    /**
     * The photo preview needs the photo list, the old design only the counter.
     */
    public function testPastRidePageShowsPhotoPreview(): void
    {
        // The client has to exist before the container is used, the kernel boots only once
        $client = $this->client();

        $photo = $this->entityManager()->getRepository(Photo::class)->createQueryBuilder('p')
            ->join('p.ride', 'r')
            ->where('p.enabled = true')
            ->andWhere('p.deleted = false')
            ->andWhere('r.enabled = true')
            ->andWhere('r.dateTime < :now')
            ->setParameter('now', new \DateTime())
            ->orderBy('p.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
        self::assertInstanceOf(Photo::class, $photo);

        $this->loginAs($client, 'cyclist@criticalmass.in');
        $client->request('GET', $this->path($photo->getRide()));

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('body.cm-v2');
        self::assertSelectorExists('.cm-pics a.cm-lead img');
        self::assertSelectorExists('.cm-sect h2 a[href$="/listphotos"]');
    }

    public function testCityTrackListShowsMenuForOwner(): void
    {
        $client = $this->client();
        $this->loginAs($client, 'cyclist@criticalmass.in');
        $city = $this->hamburg();

        $em = $this->entityManager();
        $track = $em->getRepository(Track::class)->createQueryBuilder('t')
            ->join('t.ride', 'r')
            ->join('t.user', 'u')
            ->where('r.city = :city')
            ->andWhere('u.email = :email')
            ->andWhere('t.enabled = true')
            ->andWhere('t.deleted = false')
            ->setParameter('city', $city)
            ->setParameter('email', 'cyclist@criticalmass.in')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
        self::assertInstanceOf(Track::class, $track);

        $track->setReviewed(false);
        $em->flush();

        try {
            $client->request('GET', $this->path($city, 'caldera_criticalmass_city_listtracks'));

            self::assertResponseIsSuccessful();
            self::assertSelectorExists('.cm-acc-menu .dropdown-menu a[href*="/track/range/"]');
            self::assertSelectorExists('.cm-acc-menu form[method="post"][action$="/approve"] input[name="_token"]');
        } finally {
            $track->setReviewed(true);
            $em->flush();
        }
    }

    public function testRideGalleryAndPhoto(): void
    {
        $client = $this->client();
        $photo = $this->entityManager()->getRepository(Photo::class)->findOneBy(['enabled' => true, 'deleted' => false]);
        self::assertInstanceOf(Photo::class, $photo);
        $ride = $photo->getRide();
        self::assertInstanceOf(Ride::class, $ride);

        $client->request('GET', $this->path($ride, 'caldera_criticalmass_photo_ride_list'));
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('body.cm-v2');
        self::assertSelectorExists('.cm-masonry figure');

        $client->request('GET', $this->path($photo));
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('body.cm-v2');
        self::assertSelectorExists('.cm-photo-view img#photo');
        self::assertSelectorCount(1, 'h1');
    }
}
