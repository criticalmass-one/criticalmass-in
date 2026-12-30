<?php declare(strict_types=1);

namespace Tests\Controller\V2;

use App\Criticalmass\Captcha\CaptchaInterface;
use App\Criticalmass\Router\ObjectRouterInterface;
use App\Criticalmass\SocialNetwork\FeedsApi\Dto\FeedItem;
use App\Criticalmass\SocialNetwork\FeedsApi\FeedItemProviderInterface;
use App\Design\DesignChoice;
use App\Entity\City;
use App\Entity\CityCycle;
use App\Entity\Participation;
use App\Entity\Photo;
use App\Entity\Post;
use App\Entity\Ride;
use App\Entity\RideEstimate;
use App\Entity\RideRoute;
use App\Entity\SocialNetworkProfile;
use App\Entity\Subride;
use App\Entity\User;
use App\Enum\RideDisabledReasonEnum;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Symfony\Component\HttpFoundation\Request;
use Tests\Controller\AbstractControllerTestCase;
use Tests\Criticalmass\PlannedRoute\RouteTestFiles;

/**
 * Ride and city pages of the new design: the pages added at the end of 2026 and the
 * safety and privacy rules they share with the old templates. Every test runs in a
 * transaction that is rolled back.
 */
class RideCitySafetyTest extends AbstractControllerTestCase
{
    private const string USER = 'testuser@criticalmass.in';
    private const string OTHER = 'cyclist@criticalmass.in';
    private const string ADMIN = 'admin@criticalmass.in';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();

        $_ENV['FEATURE_DESIGN_V2'] = 'true';

        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->client->getCookieJar()->set(new Cookie(DesignChoice::COOKIE, DesignChoice::V2));
        $this->em()->getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $connection = $this->em()->getConnection();

        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        }

        unset($_ENV['FEATURE_DESIGN_V2']);

        parent::tearDown();
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }

    /** @param array<string, mixed> $parameters */
    private function path(object $entity, ?string $route = null, array $parameters = []): string
    {
        return static::getContainer()->get(ObjectRouterInterface::class)->generate($entity, $route, $parameters);
    }

    private function hamburg(): City
    {
        $city = $this->em()->getRepository(City::class)->findOneBy(['city' => 'Hamburg']);
        self::assertInstanceOf(City::class, $city);

        return $city;
    }

    private function ride(string $when = '-3 days', bool $enabled = true): Ride
    {
        $ride = (new Ride())
            ->setCity($this->hamburg())
            ->setTitle('Testtour neue Ansicht')
            ->setSlug('test-' . bin2hex(random_bytes(5)))
            ->setLocation('Moorweide')
            ->setEnabled($enabled)
            ->setDateTime(new \DateTime($when));
        $ride->setLatitude(53.5607)->setLongitude(9.99);
        $this->save($ride);

        return $ride;
    }

    private function save(object ...$entities): void
    {
        foreach ($entities as $entity) {
            $this->em()->persist($entity);
        }

        $this->em()->flush();
    }

    private function get(string $path): Crawler
    {
        // Without a reboot the entities of the test would otherwise stay in the page's unit of work
        $this->em()->clear();
        $crawler = $this->client->request('GET', $path);
        self::assertResponseIsSuccessful($path);
        self::assertCount(1, $crawler->filter('body.cm-v2'), $path);

        return $crawler;
    }

    private function estimate(Ride $ride, ?string $email, int $participants): RideEstimate
    {
        $estimate = (new RideEstimate())
            ->setRide($ride)
            ->setUser(null === $email ? null : $this->getUser($email))
            ->setEstimatedParticipants($participants);
        $this->save($estimate);

        return $estimate;
    }

    private function rideRoute(Ride $ride): RideRoute
    {
        $route = (new RideRoute())
            ->setRide($ride)
            ->setUser($this->getUser(self::USER))
            ->setPolyline('_p~iF~ps|U_ulLnnqC_mqNvxq`@')
            ->setDistance(14.7)
            ->setElevationGain(85.0);
        $this->save($route);

        return $route;
    }

    public function testEstimateActionsOnlyForOwnEstimates(): void
    {
        $ride = $this->ride();
        $own = $this->estimate($ride, self::USER, 200);
        $foreign = $this->estimate($ride, self::OTHER, 300);

        self::assertCount(0, $this->get($this->path($ride))->filter('#estimates form, #estimates .cm-tbl-acts'));

        $this->loginAs($this->client, self::USER);
        $crawler = $this->get($this->path($ride));
        self::assertCount(1, $crawler->filter(sprintf('#estimates a[href$="/editestimate/%d"]', $own->getId())));
        self::assertCount(1, $crawler->filter(sprintf('#estimates form[method="post"][action$="/deleteestimate/%d"] input[name="_token"]', $own->getId())));
        self::assertCount(0, $crawler->filter(sprintf('#estimates [href$="/%1$d"], #estimates [action$="/%1$d"]', $foreign->getId())));
    }

    public function testEstimateCanBeDeletedFromTheRidePage(): void
    {
        $ride = $this->ride();
        $id = $this->estimate($ride, self::USER, 200)->getId();
        $this->loginAs($this->client, self::USER);

        $form = $this->get($this->path($ride))->filter('#estimates form[action*="/deleteestimate/"]')->form();
        $this->client->submit($form);
        self::assertResponseRedirects();

        $this->em()->clear();
        self::assertNull($this->em()->find(RideEstimate::class, $id));
    }

    public function testEstimateEditPage(): void
    {
        $ride = $this->ride();
        $id = $this->estimate($ride, self::USER, 200)->getId();
        $path = $this->path($ride, 'caldera_criticalmass_ride_editestimate', ['estimateId' => $id]);

        $this->loginAs($this->client, self::USER);
        $crawler = $this->get($path);
        self::assertSelectorTextSame('h1', 'Schätzung bearbeiten');

        $form = $crawler->filter('form.cm-form')->form();
        $form['ride_estimate_edit[estimatedParticipants]'] = '321';
        $this->client->submit($form);
        self::assertResponseRedirects();

        $this->em()->clear();
        self::assertSame(321, $this->em()->find(RideEstimate::class, $id)?->getEstimatedParticipants());
    }

    public function testGuestEstimateFormAsksForTheCaptcha(): void
    {
        $path = $this->path($this->ride(), 'caldera_criticalmass_ride_addestimate_anonymous');

        self::assertCount(1, $this->get($path)->filter('form[name="ride_estimate"] [data-controller~="captcha"], form[name="ride_estimate"] .cm-captcha, form[name="ride_estimate"] [data-sitekey]'));

        $this->loginAs($this->client, self::USER);
        self::assertCount(0, $this->get($path)->filter('form[name="ride_estimate"] [data-sitekey]'));
    }

    public function testGuestEstimateIsSavedWithASolvedCaptcha(): void
    {
        static::getContainer()->set(CaptchaInterface::class, new class implements CaptchaInterface {
            public function checkCaptcha(Request $request): bool
            {
                return true;
            }
        });

        $ride = $this->ride();
        $rideId = $ride->getId();
        static::getContainer()->get('limiter.ride_estimate_guest')->create('ip-127.0.0.1')->reset();
        static::getContainer()->get('limiter.ride_estimate_guest_attempt')->create('127.0.0.1')->reset();

        $form = $this->get($this->path($ride, 'caldera_criticalmass_ride_addestimate_anonymous'))->filter('form[name="ride_estimate"]')->form();
        $form['ride_estimate[estimatedParticipants]'] = '77';
        $this->client->submit($form);
        self::assertResponseRedirects();

        self::assertCount(1, $this->em()->getRepository(RideEstimate::class)->findBy(['ride' => $rideId, 'user' => null, 'estimatedParticipants' => 77]));
    }

    public function testRideRoutePageSavesAndRemovesARoute(): void
    {
        $ride = $this->ride('+10 days');
        $path = $this->path($ride, 'caldera_criticalmass_ride_route');
        $this->loginAs($this->client, self::USER);

        $form = $this->get($path)->filter('#ride-route-form')->form();
        $file = sys_get_temp_dir() . '/v2-route-' . bin2hex(random_bytes(5)) . '.gpx';
        file_put_contents($file, RouteTestFiles::track(61));
        $field = $form->get('ride_route[file]');
        self::assertInstanceOf(FileFormField::class, $field);
        $field->upload($file);
        $this->client->submit($form);
        unlink($file);
        self::assertResponseRedirects();

        $crawler = $this->get($this->path($this->em()->find(Ride::class, $ride->getId())));
        self::assertNotEmpty($crawler->filter('[data-controller="map--ride-map"]')->attr('data-map--ride-map-route-polyline-value'));
        self::assertCount(1, $crawler->filter('#ride-route a[href$="/routenverlauf/gpx"]'));

        $crawler = $this->get($path);
        self::assertCount(1, $crawler->filter('#ride-route-current [data-controller="map--map"]'));
        $this->client->submit($crawler->filter('#ride-route-remove')->form());
        self::assertResponseRedirects();

        self::assertCount(0, $this->get($path)->filter('#ride-route-current'));
    }

    public function testCancelledRideShowsNeitherRouteNorProfileNorParticipation(): void
    {
        $ride = $this->ride(enabled: false);
        $polyline = $this->rideRoute($ride)->getPolyline();
        $this->loginAs($this->client, self::USER);

        $crawler = $this->get($this->path($ride));
        self::assertCount(0, $crawler->filter('#ride-route, #ride-profile, form[action*="/participation/"]'));
        self::assertStringNotContainsString(htmlspecialchars($polyline), $crawler->html());
    }

    public function testCancelledRideOffersOnlyToWithdraw(): void
    {
        $ride = $this->ride('+10 days', enabled: false);
        $participation = (new Participation())
            ->setRide($ride)
            ->setUser($this->getUser(self::USER))
            ->setGoingYes(true)
            ->setGoingMaybe(false)
            ->setGoingNo(false);
        $this->save($participation);
        $this->loginAs($this->client, self::USER);

        $crawler = $this->get($this->path($ride));
        self::assertCount(1, $crawler->filter('form[action$="/participation/no"]'));
        self::assertCount(0, $crawler->filter('form[action$="/participation/yes"], form[action$="/participation/maybe"]'));
    }

    public function testRideCancelledByModerationHasNoEnableButtonForAccounts(): void
    {
        $ride = $this->ride(enabled: false);
        $ride->setDisabledReason(RideDisabledReasonEnum::CANCELLED)->setDisabledByModeration(true);
        $this->save($ride);

        $this->loginAs($this->client, self::USER);
        self::assertCount(0, $this->get($this->path($ride))->filter('form[action$="/enable"]'));

        $this->loginAs($this->client, self::ADMIN);
        self::assertCount(1, $this->get($this->path($ride))->filter('form[action$="/enable"] input[name="_token"]'));
    }

    public function testCycleEndedByModerationHasNoButtonsForAccounts(): void
    {
        $cycle = (new CityCycle())
            ->setCity($this->hamburg())
            ->setDayOfWeek(5)
            ->setWeekOfMonth(0)
            ->setLatitude(53.5)
            ->setLongitude(10.0)
            ->setTime(new \DateTime('19:00'))
            ->setValidUntil(new \DateTime('-1 month'))
            ->setDisabledByModeration(true);
        $this->save($cycle);
        $selector = sprintf('[href*="/cycles/%1$d/edit"], [href*="/cycles/%1$d/execute"], [action*="/cycles/%1$d/disable"]', $cycle->getId());

        $this->loginAs($this->client, self::USER);
        self::assertCount(0, $this->get('/hamburg/cycles/list')->filter($selector));

        $this->loginAs($this->client, self::ADMIN);
        self::assertCount(3, $this->get('/hamburg/cycles/list')->filter($selector));
    }

    public function testCityPageHidesCancelledRides(): void
    {
        $ride = $this->ride('+400 days', enabled: false);

        self::assertCount(0, $this->get('/hamburg')->filter(sprintf('#ride-list-table a[href$="%s"]', $ride->getSlug())));
    }

    /**
     * S40: Profile addresses and feed links come from visitors. Only http(s) becomes a link.
     */
    public function testUnsafeProfileAddressesAreNeverLinked(): void
    {
        $ride = $this->ride();

        foreach (['city', 'ride'] as $kind) {
            $profile = (new SocialNetworkProfile())->setNetwork('homepage')->setIdentifier('javascript:alert(document.domain)')->setEnabled(true);
            $ok = (new SocialNetworkProfile())->setNetwork('homepage')->setIdentifier('https://example.org/' . $kind)->setEnabled(true);

            if ('city' === $kind) {
                $profile->setCity($this->hamburg());
                $ok->setCity($this->hamburg());
            } else {
                $profile->setRide($ride);
                $ok->setRide($ride);
            }

            $this->save($profile, $ok);
        }

        $this->loginAs($this->client, self::USER);

        foreach (['/hamburg', $this->path($ride), '/hamburg/socialnetwork/list', $this->path($ride, 'criticalmass_socialnetwork_ride_list')] as $path) {
            self::assertCount(0, $this->get($path)->filter('a[href^="javascript:"]'), $path);
        }

        foreach (['/hamburg/socialnetwork/list', $this->path($ride, 'criticalmass_socialnetwork_ride_list')] as $path) {
            $link = $this->get($path)->filter('a[href^="https://example.org/"]');
            self::assertCount(1, $link, $path);
            self::assertSame('noopener nofollow ugc', $link->attr('rel'));
        }
    }

    public function testUnsafeFeedLinksAreNeverLinked(): void
    {
        $item = new FeedItem(
            id: 1,
            uniqueIdentifier: 'v2-test',
            permalink: 'javascript:alert(1)',
            title: 'Beitrag',
            text: 'Text',
            dateTime: new \DateTimeImmutable('-1 day'),
            hidden: false,
            deleted: false,
            createdAt: new \DateTimeImmutable('-1 day'),
            profileId: null,
        );
        $provider = $this->createStub(FeedItemProviderInterface::class);

        foreach (get_class_methods(FeedItemProviderInterface::class) as $method) {
            $provider->method($method)->willReturn([$item]);
        }

        static::getContainer()->set(FeedItemProviderInterface::class, $provider);

        $crawler = $this->get('/hamburg/socialnetwork/list-items');
        self::assertCount(1, $crawler->filter('.cm-news'));
        self::assertCount(0, $crawler->filter('.cm-news a'));
    }

    /**
     * D40: The lead picture is large enough to recognise faces.
     */
    public function testLeadPhotoIsBlurredForGuestsWhenThePhotographerWantsThat(): void
    {
        $photo = $this->em()->getRepository(Photo::class)->createQueryBuilder('p')
            ->join('p.ride', 'r')
            ->join('p.user', 'u')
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
        $ride = $photo->getRide();
        self::assertInstanceOf(Ride::class, $ride);

        foreach ($this->em()->getRepository(User::class)->findAll() as $user) {
            $user->setBlurGalleries(true);
        }

        $this->em()->flush();

        self::assertStringContainsString('gallery_photo_blurred', (string) $this->get($this->path($ride))->filter('.cm-pics a.cm-lead img')->attr('src'));

        $this->loginAs($this->client, self::OTHER);
        self::assertStringContainsString('gallery_photo_standard', (string) $this->get($this->path($ride))->filter('.cm-pics a.cm-lead img')->attr('src'));
    }

    /**
     * The hint texts are HTML, the city name in them is not.
     */
    public function testCityNameInHintTextsIsEscaped(): void
    {
        $city = $this->hamburg();
        $city->setCity('<img src=x>');
        $ride = $this->ride();
        $this->em()->flush();

        $paths = [$this->path($city), $this->path($ride)];

        foreach ($paths as $path) {
            $texts = $this->get($path)->filter('[data-modal-hint-text]')->each(static fn (Crawler $node): string => (string) $node->attr('data-modal-hint-text'));
            self::assertNotEmpty($texts, $path);
            self::assertStringNotContainsString('<img', implode('', $texts), $path);
            self::assertStringContainsString('&lt;img', implode('', $texts), $path);
        }
    }

    public function testDisabledCityOffersNothingToWrite(): void
    {
        $city = $this->hamburg();
        $ride = $this->ride();
        $city->setEnabled(false);
        $this->em()->flush();
        $path = $this->path($ride);

        // Nur die Administration erreicht die Seite noch (ContentVisibility).
        $this->loginAs($this->client, self::USER);
        $this->client->request('GET', $path);
        self::assertResponseStatusCodeSame(404);

        $this->loginAs($this->client, self::ADMIN);
        $crawler = $this->get($path);
        self::assertCount(0, $crawler->filter('#comments form, #modal-add-post'));
    }

    public function testVisibleCommentsCanBeReported(): void
    {
        $ride = $this->ride();
        $post = (new Post())->setRide($ride)->setUser($this->getUser(self::OTHER))->setText('Sichtbar')->setEnabled(true)->setDateTime(new \DateTime());
        $this->save($post);

        self::assertCount(1, $this->get($this->path($ride))->filter(sprintf('#comments a[rel="nofollow"][href$="/post/%d/report"]', $post->getId())));
    }

    public function testRideWithAMiniMassOffersItsEditLink(): void
    {
        $ride = $this->ride();
        $subride = (new Subride())->setRide($ride)->setTitle('Zubringer')->setDateTime(new \DateTime('-3 days'));
        $this->save($subride);
        $this->loginAs($this->client, self::USER);

        self::assertCount(1, $this->get($this->path($ride))->filter(sprintf('a[href$="/editsubride/%d"]', $subride->getId())));
    }

    public function testYearReview(): void
    {
        $ride = $this->ride('2019-03-29 18:00:00');
        $ride->setTitle('Tour im Jahresrückblick');
        $this->save($ride);

        $crawler = $this->get('/hamburg/jahr/2019');
        self::assertSelectorTextContains('h1', '2019');
        self::assertSame('1', $crawler->filter('#year-review-months [data-month="3"]')->attr('data-rides'));
        self::assertStringContainsString('Tour im Jahresrückblick', $crawler->filter('#year-review-rides')->text());
        self::assertCount(1, $crawler->filter('#year-review-download[href$="/hamburg/jahr/2019.png"]'));
        self::assertCount(1, $crawler->filter('#year-review-routes[href*="/hamburg/routen"]'));
    }

    public function testRouteOverlay(): void
    {
        $crawler = $this->get('/hamburg/routen');

        self::assertStringContainsString('/hamburg/routen/daten', (string) $crawler->filter('#route-overlay-map')->attr('data-map--route-overlay-map-url-value'));
        self::assertCount(2, $crawler->filter('#route-overlay-filter select'));
        self::assertCount(2, $crawler->filter('#route-overlay-legend span'));
    }

    /**
     * The length limits come from the form types and must survive the attributes of the templates.
     */
    public function testEditFormsKeepTheirLimits(): void
    {
        $ride = $this->ride('+10 days');
        $this->loginAs($this->client, self::USER);

        self::assertNotNull($this->get($this->path($ride, 'caldera_criticalmass_ride_edit'))->filter('textarea[name="ride[description]"]')->attr('maxlength'));
        self::assertNotNull($this->get($this->path($ride, 'caldera_criticalmass_ride_socialpreview'))->filter('textarea')->attr('maxlength'));
        self::assertNotNull($this->get('/hamburg/edit')->filter('textarea[name$="[longDescription]"], textarea[name$="[description]"]')->attr('maxlength'));
    }

    public function testCityEditOffersTheTimezone(): void
    {
        $this->loginAs($this->client, self::USER);

        self::assertGreaterThan(0, $this->get('/hamburg/edit')->filter('[name$="[timezone]"]')->count());
    }

    public function testRegionMapLoadsItsDataFromTheMapRoute(): void
    {
        self::assertStringContainsString('/map/regions/', $this->get('/world/europe/germany')->filter('[data-controller="map--query-map"]')->outerHtml());
    }

    /** 23:30 UTC is the next day in Berlin, but the ride's address uses the UTC date and the page shows the city's date. */
    public function testLateRideAbroadKeepsItsAddressAndLocalDate(): void
    {
        $this->hamburg()->setTimezone('America/New_York');
        $ride = $this->ride('2019-03-29 23:30:00')->setSlug(null);
        $this->save($ride);

        $crawler = $this->get('/hamburg/2019-03-29');

        self::assertSame('2019-03-29T19:30:00-04:00', $crawler->filter('[itemprop="startDate"]')->attr('content'));
        self::assertStringContainsString('29. März 2019, 19:30 Uhr', $crawler->filter('.cm-ride-when')->text());

        $dataUrl = (string) $crawler->filter('[data-map--ride-map-data-url-value]')->attr('data-map--ride-map-data-url-value');
        self::assertSame('/hamburg/2019-03-29/mapdata', $dataUrl);
        $this->client->request('GET', $dataUrl);
        self::assertResponseIsSuccessful();
    }

    public function testMiniMassesAreCopiedToALateRideAbroad(): void
    {
        $this->hamburg()->setTimezone('America/New_York');
        $oldRide = $this->ride('2019-02-22 23:30:00')->setSlug(null);
        $newRide = $this->ride('2019-03-29 23:30:00')->setSlug(null);
        $this->save($oldRide, $newRide, (new Subride())->setRide($oldRide)->setTitle('Zubringer')->setDateTime(new \DateTime('2019-02-22 18:15:00')));
        $newRideId = $newRide->getId();
        $this->loginAs($this->client, self::USER);

        $this->client->submit($this->get('/hamburg/2019-03-29/preparecopysubrides')->selectButton('Kopieren')->form());

        self::assertResponseRedirects('/hamburg/2019-03-29');
        $copy = $this->em()->getRepository(Subride::class)->findOneBy(['ride' => $newRideId]);
        self::assertInstanceOf(Subride::class, $copy);
        self::assertSame('2019-03-29 18:15', $copy->getDateTime()->format('Y-m-d H:i'));
    }

    public function testAddRidePageListsOnlyCurrentCycles(): void
    {
        $cycle = static fn (string $location): CityCycle => (new CityCycle())
            ->setDayOfWeek(5)
            ->setWeekOfMonth(0)
            ->setLatitude(53.5)
            ->setLongitude(10.0)
            ->setLocation($location)
            ->setTime(new \DateTime('19:00'));
        $city = $this->hamburg();
        $this->save(
            $cycle('Laufender Treffpunkt')->setCity($city)->setValidUntil(new \DateTime('+2 days')),
            $cycle('Abgelaufener Treffpunkt')->setCity($city)->setValidUntil(new \DateTime('-2 days')),
            $cycle('Deaktivierter Treffpunkt')->setCity($city)->setDisabledAt(new \DateTime()),
        );
        $this->loginAs($this->client, self::USER);

        $text = $this->get('/hamburg/add-ride')->filter('.cm-form-cycles')->text();

        self::assertStringContainsString('Laufender Treffpunkt', $text);
        self::assertStringNotContainsString('Abgelaufener Treffpunkt', $text);
        self::assertStringNotContainsString('Deaktivierter Treffpunkt', $text);
    }

    public function testCycleValidityUsesDateFields(): void
    {
        $this->loginAs($this->client, self::USER);

        self::assertCount(2, $this->get('/hamburg/cycles/add')->filter('input[type="date"][name^="city_cycle[valid"]'));
    }

    public function testCancelDialogNamesTheReasonsInGerman(): void
    {
        $ride = $this->ride();
        $this->loginAs($this->client, self::USER);

        $dialog = $this->get($this->path($ride))->filter('#disable-modal');

        self::assertStringContainsString('Diese Tour wurde abgesagt', $dialog->text());
        self::assertStringNotContainsString('CANCELLED', $dialog->text());

        $form = $dialog->selectButton('Tour deaktivieren')->form();
        $form['ride_disable[disabledReason]'] = RideDisabledReasonEnum::CANCELLED_WEATHER->value;
        $this->client->submit($form);

        $reason = $this->get($this->path($ride))->filter('#ride-disabled-reason')->text();
        self::assertStringContainsString('witterungsbedingt', $reason);
    }
}
