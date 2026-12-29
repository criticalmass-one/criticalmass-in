<?php declare(strict_types=1);

namespace Tests\Controller\V2;

use App\Criticalmass\Router\ObjectRouterInterface;
use App\Design\DesignChoice;
use App\Entity\City;
use App\Entity\Ride;
use App\Entity\Subride;
use App\Entity\Track;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Tests\Controller\AbstractControllerTestCase;

class TrackToolsTest extends AbstractControllerTestCase
{
    private const string USER = 'testuser@criticalmass.in';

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

    private function client(bool $login = true): KernelBrowser
    {
        $client = static::createClient();
        $client->getCookieJar()->set(new Cookie(DesignChoice::COOKIE, DesignChoice::V2));

        if ($login) {
            $this->loginAs($client, self::USER);
        }

        return $client;
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }

    /**
     * @param array<string, string> $parameters
     */
    private function path(object $entity, ?string $route = null, array $parameters = []): string
    {
        /** @var ObjectRouterInterface $router */
        $router = static::getContainer()->get(ObjectRouterInterface::class);

        return $router->generate($entity, $route, $parameters);
    }

    private function hamburgRide(): Ride
    {
        $city = $this->entityManager()->getRepository(City::class)->findOneBy(['city' => 'Hamburg']);
        self::assertInstanceOf(City::class, $city);

        $ride = $this->entityManager()->getRepository(Ride::class)->createQueryBuilder('r')
            ->where('r.city = :city')
            ->andWhere('r.dateTime < :now')
            ->andWhere('r.slug IS NULL')
            ->setParameter('city', $city)
            ->setParameter('now', new \DateTime())
            ->orderBy('r.dateTime', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        self::assertInstanceOf(Ride::class, $ride);

        return $ride;
    }

    private function assertV2Page(string $heading): void
    {
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('body.cm-v2');
        self::assertSelectorTextContains('h1', $heading);
    }

    public function testTrackUploadViewRangeAndTime(): void
    {
        $client = $this->client();
        $ride = $this->hamburgRide();
        $rideId = $ride->getId();

        // Alles, was der Upload an Tracks anlegt, wird im finally wieder entfernt –
        // auch wenn Redirect oder Assertions vorher scheitern.
        $knownTrackIds = array_map(
            static fn (Track $track): ?int => $track->getId(),
            $this->entityManager()->getRepository(Track::class)->findBy(['ride' => $rideId])
        );

        $crawler = $client->request('GET', $this->path($ride, 'caldera_criticalmass_track_upload'));
        $this->assertV2Page('Track hochladen');
        self::assertSelectorExists('form#track-upload-form.cm-form input[type=file][accept=".gpx,.fit,.tcx,.gz"]');

        $gpx = sys_get_temp_dir() . '/v2-track-tools-' . uniqid() . '.gpx';
        copy(__DIR__ . '/../../PhotoGps/data/braunschweig.gpx', $gpx);

        try {
            $form = $crawler->filter('form#track-upload-form')->form();
            $fileField = $form['form[trackFile][file]'];
            self::assertInstanceOf(FileFormField::class, $fileField);
            $fileField->upload($gpx);
            $client->submit($form);
            @unlink($gpx);

            self::assertResponseRedirects();
            $client->followRedirect();
            $this->assertV2Page($ride->getTitle());
            self::assertSelectorExists('[data-controller="map--map"]');

            $trackId = (int) preg_replace('#.*/track/view/(\d+).*#', '$1', (string) $client->getRequest()->getUri());
            $track = $this->entityManager()->getRepository(Track::class)->find($trackId);
            self::assertInstanceOf(Track::class, $track);

            if (!$track->isReviewed()) {
                self::assertSelectorExists('.cm-tt-review form[method="post"][action$="/approve"] input[name="_token"]');
            }

            $client->request('GET', $this->path($track, 'caldera_criticalmass_track_range'));
            $this->assertV2Page('Track beschneiden');
            self::assertSelectorExists('[data-controller="map--track-range-map"]');
            self::assertSelectorExists('#slider');
            self::assertSelectorNotExists('script[src*="matomo"]');
            self::assertSelectorExists('#track_range_latLngList');
            self::assertSelectorExists('#track_range_startPoint');

            $crawler = $client->request('GET', $this->path($track, 'caldera_criticalmass_track_time'));
            $this->assertV2Page('Zeit anpassen');
            self::assertSelectorExists('input[name="form[startDate]"]');
            self::assertSelectorExists('input[name="form[startTime]"]');

            // Der Track beginnt danach zur eingegebenen Zeit, nicht um denselben Abstand davor.
            $timeForm = $crawler->filter('form.cm-form')->form();
            $timeForm['form[startDate]'] = '2026-03-10';
            $timeForm['form[startTime]'] = '19:15';
            $client->submit($timeForm);
            self::assertResponseRedirects('/track/list');

            $crawler = $client->request('GET', $this->path($track, 'caldera_criticalmass_track_time'));
            $timeForm = $crawler->filter('form.cm-form')->form();
            self::assertSame('2026-03-10', $timeForm['form[startDate]']->getValue());
            self::assertSame('19:15', $timeForm['form[startTime]']->getValue());

            // Eingegeben wird Ortszeit, gespeichert UTC.
            $em = $this->entityManager();
            $em->clear();
            $moved = $em->getRepository(Track::class)->find($trackId);
            self::assertSame('2026-03-10 18:15', $moved?->getStartDateTime()?->format('Y-m-d H:i'));

            $client->request('GET', $this->path($moved, 'caldera_criticalmass_track_download'));
            self::assertResponseIsSuccessful();
            self::assertResponseHeaderSame('Content-Type', 'application/gpx+xml');
            self::assertStringStartsWith('attachment; filename="Critical Mass Hamburg ', (string) $client->getResponse()->headers->get('Content-Disposition'));
            self::assertStringContainsString('<gpx', $client->getInternalResponse()->getContent());
        } finally {
            @unlink($gpx);

            $em = $this->entityManager();
            foreach ($em->getRepository(Track::class)->findBy(['ride' => $rideId]) as $track) {
                if (!in_array($track->getId(), $knownTrackIds, true)) {
                    $em->remove($track);
                }
            }
            $em->flush();
        }
    }

    public function testTrackWithoutFileIsNotFound(): void
    {
        $client = $this->client();
        $track = $this->entityManager()->getRepository(Track::class)->findOneBy([
            'user' => $this->getUser(self::USER),
            'trackFilename' => null,
            'deleted' => false,
        ]);
        self::assertInstanceOf(Track::class, $track);

        foreach (['download', 'range'] as $action) {
            $client->request('GET', sprintf('/track/%s/%d', $action, $track->getId()));
            self::assertResponseStatusCodeSame(404);
        }
    }

    public function testStravaImportIsSwitchedOff(): void
    {
        $client = $this->client();
        $client->request('GET', $this->path($this->hamburgRide(), 'caldera_criticalmass_strava_auth'));

        self::assertResponseStatusCodeSame(404);
    }

    public function testSubridePages(): void
    {
        $client = $this->client();
        $ride = $this->hamburgRide();

        $client->request('GET', $this->path($ride, 'caldera_criticalmass_subride_add'));
        $this->assertV2Page('Mini-Mass eintragen');
        self::assertSelectorExists('[data-controller="map--form-map"]');
        self::assertSelectorExists('input[name="subride[title]"]');

        $client->request('GET', $this->path($ride, 'caldera_criticalmass_subride_preparecopy'));
        $this->assertV2Page('Mini-Masses kopieren');

        $em = $this->entityManager();
        $ride = $em->getRepository(Ride::class)->find($ride->getId());
        $subride = (new Subride())
            ->setRide($ride)
            ->setUser($this->getUser(self::USER))
            ->setDateTime($ride->getDateTime())
            ->setTitle('Zubringer V2-Test')
            ->setLocation('Bahnhof')
            ->setLatitude(53.55)
            ->setLongitude(9.93);
        $em->persist($subride);
        $em->flush();

        try {
            $client->request('GET', $this->path($subride, 'caldera_criticalmass_subride_edit'));
            $this->assertV2Page('Mini-Mass bearbeiten');
            self::assertInputValueSame('subride[title]', 'Zubringer V2-Test');
        } finally {
            $em = $this->entityManager();
            $em->remove($em->getRepository(Subride::class)->find($subride->getId()));
            $em->flush();
        }
    }

    public function testSubrideCopyIsAPostFormWithToken(): void
    {
        $client = $this->client();
        $newRide = $this->hamburgRide();

        $em = $this->entityManager();
        $oldRide = $em->getRepository(Ride::class)->createQueryBuilder('r')
            ->where('r.city = :city')
            ->andWhere('r.dateTime < :dateTime')
            ->setParameter('city', $newRide->getCity())
            ->setParameter('dateTime', $newRide->getDateTime())
            ->orderBy('r.dateTime', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
        self::assertInstanceOf(Ride::class, $oldRide);

        $subride = (new Subride())
            ->setRide($oldRide)
            ->setUser($this->getUser(self::USER))
            ->setDateTime($oldRide->getDateTime())
            ->setTitle('Zubringer V2-Kopiertest')
            ->setLocation('Bahnhof')
            ->setLatitude(53.55)
            ->setLongitude(9.93);
        $em->persist($subride);
        $em->flush();

        try {
            $crawler = $client->request('GET', $this->path($newRide, 'caldera_criticalmass_subride_preparecopy'));
            $this->assertV2Page('Mini-Masses kopieren');
            self::assertSelectorTextContains('.cm-tt-subrides', 'Zubringer V2-Kopiertest');

            $copyPath = $this->path($oldRide, 'caldera_criticalmass_subride_copy', [
                'newDate' => $newRide->getDateTime()->format('Y-m-d'),
            ]);

            $form = $crawler->filter('.cm-tt-actions form');
            self::assertCount(1, $form);
            self::assertSame('post', strtolower((string) $form->attr('method')));
            self::assertSame($copyPath, $form->attr('action'));
            self::assertNotSame('', (string) $form->filter('input[type="hidden"][name="_token"]')->attr('value'));
            self::assertSame('Kopieren', trim($form->filter('button[type="submit"].cm-btn.cm-btn-go')->text()));
            self::assertCount(0, $crawler->filter('a[href*="/copysubrides/"]'));
        } finally {
            $em = $this->entityManager();
            $em->remove($em->getRepository(Subride::class)->find($subride->getId()));
            $em->flush();
        }
    }

    public function testSocialPreview(): void
    {
        $client = $this->client();
        $client->request('GET', $this->path($this->hamburgRide(), 'caldera_criticalmass_ride_socialpreview'));

        $this->assertV2Page('Social-Media-Vorschau');
        self::assertSelectorExists('form.cm-form textarea');
    }

    public function testAnonymousEstimate(): void
    {
        $client = $this->client(false);
        $client->request('GET', $this->path($this->hamburgRide(), 'caldera_criticalmass_ride_addestimate_anonymous'));

        $this->assertV2Page('Teilnehmerzahl ergänzen');
        self::assertSelectorExists('.cm-solo input[name="ride_estimate[estimatedParticipants]"]');
    }
}
