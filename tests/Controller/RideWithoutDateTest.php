<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Criticalmass\RideDuplicates\DuplicateFinder\DuplicateFinder;
use App\Criticalmass\YearReview\CityYearReviewBuilder;
use App\Criticalmass\YearReview\UserYearReviewBuilder;
use App\Entity\City;
use App\Entity\Participation;
use App\Entity\Photo;
use App\Entity\Ride;
use App\Entity\RideEstimate;
use App\Entity\Track;
use App\Enum\RideDisabledReasonEnum;
use App\Repository\RideRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Neue Touren brauchen ein Datum. Im Bestand gibt es Touren ohne; Seiten, Statistik und
 * Pruefungen kommen damit zurecht. Transaktions-isoliert.
 */
final class RideWithoutDateTest extends AbstractControllerTestCase
{
    private const string USER = 'testuser@criticalmass.in';

    private KernelBrowser $client;
    private City $city;
    private Ride $ride;
    private int $photoId = 0;

    protected function tearDown(): void
    {
        $this->em()->getConnection()->rollBack();
        unset($_ENV['FEATURE_DESIGN_V2']);

        parent::tearDown();
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }

    private function boot(string $design): void
    {
        $_ENV['FEATURE_DESIGN_V2'] = 'v2' === $design ? 'true' : 'false';
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->client->getCookieJar()->set(new Cookie('cm_design', $design));
        $em = $this->em();
        $em->getConnection()->beginTransaction();

        $city = $em->getRepository(City::class)->findOneBy(['city' => 'Hamburg']);
        self::assertInstanceOf(City::class, $city);
        $this->city = $city;
        $user = $this->getUser(self::USER);

        $this->ride = (new Ride())->setCity($city)->setTitle('Tour ohne Datum')->setSlug('ohne-datum')
            ->setEstimatedParticipants(32000)->setEstimatedDistance(400)->setEstimatedDuration(40);
        $withoutSlug = (new Ride())->setCity($city)->setTitle('Tour ohne Datum und Slug');
        $track = (new Track())->setUser($user)->setRide($this->ride)->setDistance(12)
            ->setTrackFilename('ohne-datum.gpx')->setCreationDateTime(new \DateTime());
        $photo = new Photo();
        $photo->setUser($user)->setRide($this->ride)->setCity($city)->setImageName('ohne-datum.jpg');
        $participation = (new Participation())->setUser($user)->setRide($this->ride)->setGoingYes(true);
        $estimate = (new RideEstimate())->setRide($this->ride)->setUser($user)->setEstimatedParticipants(32000);

        foreach ([$this->ride, $withoutSlug, $track, $photo, $participation, $estimate] as $entity) {
            $em->persist($entity);
        }

        $em->flush();
        $photoId = $photo->getId();
        $rideId = $this->ride->getId();
        $em->clear();
        $this->city = $em->find(City::class, $city->getId()) ?? self::fail();
        $this->ride = $em->find(Ride::class, $rideId) ?? self::fail();
        $this->photoId = (int) $photoId;
        self::assertNull($this->ride->getDateTime());
    }

    /** @return iterable<string, array{string}> */
    public static function designs(): iterable
    {
        yield 'bisherige Ansicht' => ['v1'];
        yield 'neue Ansicht' => ['v2'];
    }

    #[DataProvider('designs')]
    public function testPagesOpen(string $design): void
    {
        $this->boot($design);
        $this->loginAs($this->client, self::USER);
        $this->client->followRedirects();
        $failed = [];

        foreach ([
            '/hamburg', '/hamburg/list', '/hamburg/statistic', '/hamburg/galleries', '/hamburg/ohne-datum', '/hamburg/ohne-datum/edit',
            '/hamburg/ohne-datum/addsubride', '/hamburg/ohne-datum/listphotos', '/photo/' . $this->photoId, '/hamburg/ohne-datum/photo/' . $this->photoId, '/hamburg/ohne-datum/addphoto',
            '/statistic', '/statistic/top', '/profile/participation/list', '/photos/list', '/track/list', '/profile/', '/hamburg/jahr', '/profile/jahr',
            '/hamburg/ohne-datum/addtrack', '/hamburg/ohne-datum/ical', '/hamburg/ohne-datum/managephotos', '/hamburg/ohne-datum/socialpreview',
            '/hamburg/ohne-datum/mapdata', '/hamburg/ohne-datum/routenverlauf', '/hamburg/ohne-datum/addestimate',
            '/hamburg/ohne-datum/socialnetwork/list', '/hamburg/ohne-datum/preparecopysubrides',
            '/hamburg/ohne-datum/relocatephotos', '/hamburg/ohne-datum/addphoto-legacy', '/hamburg/ohne-datum/anonymousestimate',
            '/api/hamburg/ohne-datum', '/api/hamburg/ohne-datum/estimates', '/api/hamburg/ohne-datum/listPhotos', '/api/hamburg/ohne-datum/listTracks',
            '/api/ride?citySlug=hamburg&size=500&extended=true', '/api/ride?size=500&orderBy=dateTime&orderDirection=DESC', '/timeline', '/', '/calendar', '/search/prefetch', '/search?query=Tour+ohne+Datum', '/hamburg/ical', '/hamburg/cycles/list',
        ] as $path) {
            $this->client->request('GET', $path);
            $status = $this->client->getResponse()->getStatusCode();

            if ($status >= 400) {
                $failed[$path] = $status . ' ' . trim(substr($this->client->getCrawler()->filter('title')->text(''), 0, 200));
            }
        }

        self::assertSame([], $failed);
    }

    public function testListsAndReviewsLeaveItOut(): void
    {
        $this->boot('v1');
        $container = static::getContainer();
        $years = $container->get(CityYearReviewBuilder::class)->yearsWithRides($this->city);
        $dated = array_unique(array_map(
            static fn (Ride $ride): int => (int) (clone $ride->getDateTime())->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('Y'),
            array_filter($this->em()->getRepository(Ride::class)->findBy(['city' => $this->city]), static fn (Ride $ride): bool => null !== $ride->getDateTime()),
        ));
        sort($dated);
        sort($years);
        self::assertSame($dated, $years);

        $container->get(UserYearReviewBuilder::class)->years($this->getUser(self::USER));

        foreach ($container->get(RideRepository::class)->findMostPopularRides() as $ride) {
            self::assertNotNull($ride->getDateTime());
        }

        foreach ((new DuplicateFinder($container->get('doctrine')))->setCity($this->city)->findDuplicates() as $rides) {
            foreach ($rides as $ride) {
                self::assertNotNull($ride->getDateTime());
            }
        }
    }

    public function testItDoesNotKeepOtherRidesFromBeingValidated(): void
    {
        $this->boot('v1');
        $validator = static::getContainer()->get(ValidatorInterface::class);
        $dated = (new Ride())->setCity($this->city)->setTitle('Neue Tour')->setDateTime(new \DateTime('2031-05-07 17:00'));

        self::assertCount(0, $validator->validate($dated));

        $violations = $validator->validate((new Ride())->setCity($this->city)->setTitle('Neue Tour'));
        self::assertCount(1, $violations);
        self::assertSame('dateTime', $violations[0]->getPropertyPath());
        self::assertSame('Bitte gib Datum und Uhrzeit der Tour an.', $violations[0]->getMessage());
    }

    #[DataProvider('designs')]
    public function testTheFormAsksForADate(string $design): void
    {
        $this->boot($design);
        $this->loginAs($this->client, self::USER);
        $before = $this->em()->getRepository(Ride::class)->count([]);

        foreach (['/hamburg/add-ride', '/hamburg/ohne-datum/edit'] as $path) {
            $form = $this->client->request('GET', $path)->filter('form[name="ride"]')->form([
                'ride[title]' => 'Tour mit leerem Datum', 'ride[dateTime][date]' => '', 'ride[dateTime][time]' => '',
            ]);
            $this->client->submit($form);

            self::assertResponseIsSuccessful($path);
            self::assertStringContainsString('Bitte gib Datum und Uhrzeit der Tour an.', (string) $this->client->getResponse()->getContent(), $path);
        }

        $this->em()->clear();
        self::assertSame($before, $this->em()->getRepository(Ride::class)->count([]));
        self::assertCount(0, $this->em()->getRepository(Ride::class)->findBy(['title' => 'Tour mit leerem Datum']));
    }

    #[DataProvider('designs')]
    public function testItCanBeCancelled(string $design): void
    {
        $this->boot($design);
        $this->loginAs($this->client, self::USER);

        $this->client->submit($this->client->request('GET', '/hamburg/ohne-datum')->filter('#disable-modal form')->form([
            'ride_disable[disabledReason]' => RideDisabledReasonEnum::cases()[0]->value,
        ]));

        self::assertResponseRedirects();
        $rideId = $this->ride->getId();
        $this->em()->clear();
        self::assertFalse($this->em()->find(Ride::class, $rideId)?->isEnabled());
    }
}
