<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Design\DesignChoice;
use App\Criticalmass\Geo\Coord\Coord;
use App\Criticalmass\MassTrackImport\FileTrackImporter\FileTrackImporterInterface;
use App\Criticalmass\MassTrackImport\Review\TrackReviewAssembler;
use App\Criticalmass\Visibility\ContentPlace;
use App\Entity\BlockedCity;
use App\Entity\Board;
use App\Entity\City;
use App\Entity\CityCycle;
use App\Entity\ForumSubscription;
use App\Entity\Location;
use App\Entity\Photo;
use App\Entity\Post;
use App\Entity\Region;
use App\Entity\Ride;
use App\Entity\SocialNetworkProfile;
use App\Entity\Subride;
use App\Entity\Thread;
use App\Entity\Track;
use App\Entity\TrackImportCandidate;
use App\Entity\User;
use App\Criticalmass\MassTrackImport\Matching\DoctrineCandidateRideFinder;
use App\Mcp\Tool\GetPhotoTool;
use App\Mcp\Tool\GetPostTool;
use App\Mcp\Tool\GetTrackTool;
use App\Mcp\Tool\McpToolException;
use App\Mcp\Tool\PhotoListTool;
use App\Mcp\Tool\RidePhotosTool;
use App\Mcp\Tool\TrackListTool;
use App\Repository\ThreadRepository;
use App\Repository\TrackImportCandidateRepository;
use App\Repository\SocialNetworkProfileRepository;
use App\Repository\RideRepository;
use App\Repository\PostRepository;
use App\Repository\PhotoRepository;
use App\Security\ServiceToken\ServiceToken;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Inhalte einer abgeschalteten Stadt oder eines abgeschalteten Forums und einer
 * gesperrten Stadt (ContentVisibility). Transaktions-isoliert.
 */
class ClosedPlaceTest extends AbstractControllerTestCase
{
    private const string OWNER = 'testuser@criticalmass.in';
    private const string OTHER = 'photodownloader@criticalmass.in';
    private const string ADMIN = 'admin@criticalmass.in';

    private KernelBrowser $client;

    /** @var array<string, string|int> Platzhalter der Adressen */
    private array $ids;

    protected function setUp(): void
    {
        // Nur waehlbar; ohne Cookie bleibt es bei der alten Ansicht.
        $_ENV['FEATURE_DESIGN_V2'] = 'true';
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em()->getConnection()->beginTransaction();
        $this->ids = $this->createContent();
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

    private function hamburg(): City
    {
        $city = $this->em()->getRepository(City::class)->findOneBy(['city' => 'Hamburg']);
        self::assertInstanceOf(City::class, $city);

        return $city;
    }

    private function user(string $email): User
    {
        $user = $this->em()->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    /** @return array<string, string|int> */
    private function createContent(): array
    {
        $em = $this->em();
        $city = $this->hamburg();
        $photo = $em->getRepository(Photo::class)->findOneBy(['imageName' => 'hamburg_ride_001.jpg']);
        self::assertInstanceOf(Photo::class, $photo);
        $ride = $photo->getRide();
        self::assertInstanceOf(Ride::class, $ride);
        $owner = $this->user(self::OWNER);
        $track = $em->getRepository(Track::class)->findOneBy(['ride' => $ride, 'user' => $owner]);
        self::assertInstanceOf(Track::class, $track);
        // Andere Testklassen aendern den Bestand; hier zaehlt nur der Zustand der Stadt.
        $track->setEnabled(true)->setDeleted(false);
        $photo->setEnabled(true)->setDeleted(false);
        $ride->setEnabled(true)->setRestrictedPhotoAccess(false);
        $board = new Board();
        $board->setSlug('eigenes-forum');
        $board->setTitle('Eigenes Forum');
        $board->setEnabled(true);
        $board->setPosition(9);
        $em->persist($board);

        $subride = (new Subride())->setRide($ride)->setUser($owner)->setTitle('Mini')->setLocation('Ort')->setDateTime(new \DateTime('2026-09-24 17:00'));
        $profile = (new SocialNetworkProfile())->setRide($ride)->setNetwork('homepage')->setIdentifier('https://tour.example/')->setCreatedAt(new \DateTime())->setFeedsProfileId(9101);
        $subrideProfile = (new SocialNetworkProfile())->setSubride($subride)->setNetwork('homepage')->setIdentifier('https://mini.example/')->setCreatedAt(new \DateTime())->setFeedsProfileId(9102);
        $cityThread = $this->thread($owner, 'Stadtthema')->setCity($city);
        $boardThread = $this->thread($owner, 'Forenthema')->setBoard($board);
        $ridePost = (new Post())->setUser($owner)->setText('Tourkommentar')->setRide($ride);
        $photoPost = (new Post())->setUser($owner)->setText('Fotokommentar')->setPhoto($photo);
        $ride->setEstimatedParticipants(29999)->setEstimatedDistance(999.0)->setEstimatedDuration(239.0);

        foreach ([$subride, $profile, $subrideProfile, $cityThread, $boardThread, $ridePost, $photoPost] as $entity) {
            $em->persist($entity);
        }

        $em->flush();

        $ids = [
            '{ride}' => $ride->getDateTime()->format('Y-m-d'),
            '{rideId}' => (int) $ride->getId(),
            '{photo}' => (int) $photo->getId(),
            '{track}' => (int) $track->getId(),
            '{subride}' => (int) $subride->getId(),
            '{profile}' => (int) $profile->getId(),
            '{cityProfile}' => (int) $em->getRepository(SocialNetworkProfile::class)->findOneBy(['city' => $city])?->getId(),
            '{cityThread}' => (string) $cityThread->getSlug(),
            '{boardThread}' => (string) $boardThread->getSlug(),
            '{cityPost}' => (int) $cityThread->getFirstPost()?->getId(),
            '{boardPost}' => (int) $boardThread->getFirstPost()?->getId(),
            '{ridePost}' => (int) $ridePost->getId(),
            '{photoPost}' => (int) $photoPost->getId(),
        ];
        $em->clear();

        return $ids;
    }

    private function thread(User $user, string $title): Thread
    {
        $post = (new Post())->setUser($user)->setText($title . ' Suchwort');
        $thread = (new Thread())->setTitle($title)->setSlug(strtolower($title) . '-' . uniqid())->setFirstPost($post)->setLastPost($post);
        $post->setThread($thread);
        $this->em()->persist($post);

        return $thread;
    }

    private function closeCity(): void
    {
        $this->hamburg()->setEnabled(false);
        $this->em()->flush();
        $this->em()->clear();
    }

    private function blockCity(): void
    {
        $this->em()->persist((new BlockedCity())->setCity($this->hamburg())->setDescription('Hinweis zur Sperre'));
        $this->em()->flush();
        $this->em()->clear();
    }

    private function closeBoard(): void
    {
        $this->em()->getConnection()->executeStatement("UPDATE board SET enabled = false WHERE slug = 'eigenes-forum'");
        $this->em()->clear();
    }

    /** @param array<string, string> $server */
    private function statusOf(string $path, string $method = 'GET', array $server = [], ?string $content = null): int
    {
        $this->client->request($method, strtr($path, $this->ids), [], [], $server, $content);

        return $this->client->getResponse()->getStatusCode();
    }

    /** @param array<string, string> $server */
    private function body(string $path, array $server = []): string
    {
        self::assertSame(200, $this->statusOf($path, server: $server), $path);

        return (string) $this->client->getResponse()->getContent();
    }

    /** @return array<string, string> */
    private function service(): array
    {
        return ['HTTP_' . strtoupper(str_replace('-', '_', ServiceToken::HEADER)) => 'test-service-token', 'CONTENT_TYPE' => 'application/json'];
    }

    /** @return iterable<string, array{string}> */
    public static function pages(): iterable
    {
        $paths = [
            '/hamburg/{ride}/listphotos', '/hamburg/{ride}/mapdata', '/hamburg/{ride}/profil', '/hamburg/{ride}/ical',
            '/hamburg/{ride}/edit', '/hamburg/{ride}/addsubride', '/hamburg/{ride}/editsubride/{subride}',
            '/hamburg/{ride}/socialnetwork/list', '/hamburg/{ride}/addtrack', '/hamburg/{ride}/anonymousestimate',
            '/socialnetwork/{profile}/edit', '/socialnetwork/{cityProfile}/edit', '/photo/{photo}',
            '/post/write/ride/{rideId}', '/post/write/photo/{photo}', '/hamburg/thread/{cityThread}',
            '/api/hamburg/{ride}', '/api/hamburg/{ride}/subride', '/api/hamburg/{ride}/{subride}',
            '/api/hamburg/{ride}/listPhotos', '/api/hamburg/{ride}/listTracks', '/api/hamburg/{ride}/estimates', '/api/hamburg/{ride}/weather',
            '/api/photo/{photo}', '/api/track/{track}', '/api/post/{ridePost}', '/api/post/{photoPost}', '/api/post/{cityPost}',
        ];

        foreach ($paths as $path) {
            yield $path => [$path];
        }
    }

    #[DataProvider('pages')]
    public function testContentOfADisabledCityIsNotFound(string $path): void
    {
        $this->loginAs($this->client, self::OTHER);
        self::assertNotSame(404, $this->statusOf($path), 'Vorher gibt es die Seite.');

        $this->closeCity();
        self::assertSame(404, $this->statusOf($path));

        // Kommentare nimmt eine abgeschaltete Stadt von niemandem an.
        if (str_starts_with($path, '/post/write/')) {
            return;
        }

        $this->loginAs($this->client, self::ADMIN);
        self::assertNotSame(404, $this->statusOf($path), 'Die Administration erreicht sie weiter.');
    }

    /** Dieselben Seiten bei einer gesperrten Stadt. */
    #[DataProvider('pages')]
    public function testContentOfABlockedCityIsNotFound(string $path): void
    {
        $this->loginAs($this->client, self::OTHER);
        $this->blockCity();
        self::assertSame(404, $this->statusOf($path));
    }

    public function testCityPagesOfABlockedCityAreNotFound(): void
    {
        $this->blockCity();

        foreach (['/list', '/galleries', '/locations', '/ical', '/termin.png', '/widget', '/routen', '/tracks', '/jahr', '/listthreads'] as $path) {
            self::assertSame(404, $this->statusOf('/hamburg' . $path), $path);
        }
    }

    public function testTheBlockNoticeStaysOnCityAndRidePage(): void
    {
        $this->blockCity();

        self::assertStringContainsString('Hinweis zur Sperre', $this->body('/hamburg'));
        self::assertStringContainsString('Hinweis zur Sperre', $this->body('/hamburg/{ride}'));
    }

    public function testTheRidePageOfADisabledCityIsNotFound(): void
    {
        $this->closeCity();
        self::assertSame(404, $this->statusOf('/hamburg/{ride}'));
    }

    /** Eine abgesagte Tour ist etwas anderes als eine abgeschaltete Stadt. */
    public function testACancelledRideStaysVisibleAndTakesComments(): void
    {
        $ride = $this->em()->find(Ride::class, $this->ids['{rideId}']);
        self::assertInstanceOf(Ride::class, $ride);
        $ride->setEnabled(false);
        $this->em()->flush();
        $this->em()->clear();
        $this->loginAs($this->client, self::OTHER);

        self::assertSame(200, $this->statusOf('/api/hamburg/{ride}'));
        self::assertSame(200, $this->statusOf('/post/write/ride/{rideId}'));
        self::assertSame(200, $this->statusOf('/photo/{photo}'));
    }

    public function testWritesToADisabledCityAreRefusedExceptForServices(): void
    {
        $this->closeCity();
        $this->loginAs($this->client, self::OTHER);

        self::assertSame(404, $this->statusOf('/socialnetwork/{profile}/disable', 'POST'));
        self::assertSame(404, $this->statusOf('/socialnetwork/{cityProfile}/disable', 'POST'));
        self::assertSame(404, $this->statusOf('/hamburg/{ride}/edit', 'POST'));
        self::assertSame(404, $this->statusOf('/hamburg/{ride}/disable', 'POST'));
        self::assertSame(200, $this->statusOf('/api/hamburg/{ride}', 'POST', $this->service(), '{"title":"Neuer Titel"}'));
    }

    public function testOwnContentStaysReachable(): void
    {
        $this->closeCity();
        $this->loginAs($this->client, self::OWNER);

        foreach (['/track/view/{track}', '/photo/{photo}', '/hamburg/{ride}/managephotos', '/api/photo/{photo}', '/api/track/{track}', '/track/list', '/photos/list'] as $path) {
            self::assertSame(200, $this->statusOf($path), $path);
        }

        // Der eigene Kommentar laesst sich zurueckziehen, aber nicht mehr aendern.
        self::assertSame(403, $this->statusOf('/post/edit/{ridePost}'));

        $this->loginAs($this->client, self::OTHER);
        self::assertSame(404, $this->statusOf('/hamburg/{ride}/managephotos'));
    }

    public function testAMiniMassBelongsToTheRideOfItsAddress(): void
    {
        $other = static::getContainer()->get(RideRepository::class)->createQueryBuilder('r')
            ->where('r.city = :city')->andWhere('r.id <> :ride')->setMaxResults(1)
            ->setParameter('city', $this->hamburg())->setParameter('ride', $this->ids['{rideId}'])
            ->getQuery()->getOneOrNullResult();
        self::assertInstanceOf(Ride::class, $other);
        $this->ids['{other}'] = $other->getDateTime()->format('Y-m-d');
        $this->loginAs($this->client, self::OTHER);

        self::assertSame(200, $this->statusOf('/hamburg/{ride}/editsubride/{subride}'));
        self::assertSame(404, $this->statusOf('/hamburg/{other}/editsubride/{subride}'));
        self::assertSame(200, $this->statusOf('/api/hamburg/{ride}/{subride}'));
        self::assertSame(404, $this->statusOf('/api/hamburg/{other}/{subride}'));
    }

    public function testAProfileBelongsToTheCityOfItsAddress(): void
    {
        self::assertSame(404, $this->statusOf('/api/berlin/socialnetwork-profiles/{cityProfile}', 'POST', $this->service(), '{}'));
        self::assertSame(404, $this->statusOf('/api/berlin/socialnetwork-profiles/{cityProfile}', 'DELETE', $this->service()));
        self::assertSame(200, $this->statusOf('/api/hamburg/socialnetwork-profiles/{cityProfile}', 'POST', $this->service(), '{}'));
        self::assertSame(200, $this->statusOf('/api/hamburg/socialnetwork-profiles/{profile}', 'POST', $this->service(), '{}'), 'Profil einer Tour der Stadt');

        $own = (new SocialNetworkProfile())->setUser($this->user(self::OWNER))->setNetwork('homepage')->setIdentifier('https://konto.example/')->setCreatedAt(new \DateTime());
        $this->em()->persist($own);
        $this->em()->flush();
        $this->ids['{own}'] = (int) $own->getId();
        self::assertSame(200, $this->statusOf('/api/berlin/socialnetwork-profiles/{own}', 'POST', $this->service(), '{}'), 'Das Profil eines Kontos gehoert zu keiner Stadt');
    }

    public function testApiListsLeaveOutADisabledCityButKeepTheOthers(): void
    {
        $ids = fn (string $path, array $server = []): array => array_column(json_decode($this->body($path, $server), true), 'id');
        $lists = ['/api/photo?size=500' => '{photo}', '/api/track?size=500' => '{track}', '/api/post?size=500' => '{ridePost}'];

        foreach ($lists as $path => $id) {
            self::assertContains($this->ids[$id], $ids($path), $path);
        }

        $this->closeCity();

        foreach ($lists as $path => $id) {
            self::assertNotContains($this->ids[$id], $ids($path), $path);
            self::assertNotSame([], $ids($path), $path);
            self::assertNotContains($this->ids[$id], $ids($path . '&includeDisabledCities=true'), $path);
        }

        self::assertSame(404, $this->statusOf('/api/photo?citySlug=hamburg'));
        self::assertContains($this->ids['{photo}'], $ids('/api/photo?size=500&citySlug=hamburg', $this->service()));
        self::assertContains($this->ids['{track}'], $ids('/api/track?size=500&citySlug=hamburg', $this->service()));
        self::assertNotContains($this->ids['{profile}'], array_column(json_decode($this->body('/api/socialnetwork-profiles?size=1000'), true)['data'] ?? [], 'id'));
    }

    /** Eine genannte offene Stadt oeffnet nur sich selbst, auch neben einem weiteren Filter. */
    public function testNamingAnOpenCityDoesNotOpenAnotherOne(): void
    {
        $lists = ['photo' => '{photo}', 'track' => '{track}', 'post' => '{ridePost}', 'ride' => '{rideId}'];
        $ids = fn (string $list): array => array_column(json_decode($this->body('/api/' . $list . '?citySlug=berlin&rideIdentifier={rideId}'), true), 'id');

        foreach ($lists as $list => $id) {
            self::assertContains($this->ids[$id], $ids($list), $list);
        }

        $this->closeCity();

        foreach ($lists as $list => $id) {
            self::assertNotContains($this->ids[$id], $ids($list), $list);
        }
    }

    public function testServicesReadPhotosAndPostsOfARideInADisabledCity(): void
    {
        $this->closeCity();
        $ride = json_decode($this->body('/api/hamburg/{ride}', $this->service()), true);

        self::assertContains($this->ids['{photo}'], array_column($ride['photos'], 'id'));
        self::assertNotSame([], $ride['posts']);
    }

    public function testApiKeepsDistanceAndDurationWithinTheFrame(): void
    {
        self::assertSame(400, $this->statusOf('/api/hamburg/{ride}', 'POST', $this->service(), '{"estimated_duration":1000}'));
        self::assertSame(400, $this->statusOf('/api/hamburg/{ride}', 'POST', $this->service(), '{"estimated_distance":5000}'));
        self::assertSame(200, $this->statusOf('/api/hamburg/{ride}', 'POST', $this->service(), '{"estimated_duration":3,"estimated_distance":20}'));
    }

    public function testMcpFollowsTheSameRule(): void
    {
        $container = static::getContainer();
        $calls = [
            [GetPhotoTool::class, ['photoId' => $this->ids['{photo}']]],
            [GetTrackTool::class, ['trackId' => $this->ids['{track}']]],
            [GetPostTool::class, ['postId' => $this->ids['{ridePost}']]],
            [RidePhotosTool::class, ['citySlug' => 'hamburg', 'rideIdentifier' => $this->ids['{ride}']]],
        ];

        foreach ($calls as [$tool, $arguments]) {
            self::assertNotSame('', $container->get($tool)->call($arguments));
        }

        $this->closeCity();

        foreach ($calls as [$tool, $arguments]) {
            try {
                $container->get($tool)->call($arguments);
                self::fail($tool);
            } catch (McpToolException) {
                $this->addToAssertionCount(1);
            }
        }

        self::assertSame([], json_decode($container->get(PhotoListTool::class)->call(['citySlug' => 'hamburg']), true));
        self::assertSame([], json_decode($container->get(TrackListTool::class)->call(['citySlug' => 'hamburg']), true));
    }

    public function testADisabledBoardHidesItsThreadsAndPosts(): void
    {
        $paths = ['/boards/eigenes-forum', '/boards/eigenes-forum/thread/{boardThread}', '/api/post/{boardPost}'];
        $this->loginAs($this->client, self::OTHER);

        foreach ($paths as $path) {
            self::assertSame(200, $this->statusOf($path), $path);
        }

        self::assertStringContainsString('Forenthema', $this->body('/boards/search?q=Suchwort'));
        $this->closeBoard();

        foreach ($paths as $path) {
            self::assertSame(404, $this->statusOf($path), $path);
        }

        self::assertStringNotContainsString('Forenthema', $this->body('/boards/search?q=Suchwort'));
        self::assertStringContainsString('Stadtthema', $this->body('/boards/search?q=Suchwort'));
        self::assertNotContains('Forenthema', array_map(static fn (Thread $thread): ?string => $thread->getTitle(), static::getContainer()->get(ThreadRepository::class)->findForTimelineThreadCollector()));

        $this->loginAs($this->client, self::ADMIN);

        foreach ($paths as $path) {
            self::assertSame(200, $this->statusOf($path), $path);
        }
    }

    public function testForumListsLeaveOutADisabledCity(): void
    {
        $em = $this->em();
        $texts = fn (): array => array_map(static fn (Post $post): ?string => $post->getText(), static::getContainer()->get(PostRepository::class)->queryForumPostsByUser($this->user(self::OWNER))->getResult());

        self::assertContains('Stadtthema Suchwort', $texts());
        self::assertStringContainsString('Stadtthema', $this->body('/boards/search?q=Suchwort'));
        $this->closeCity();
        self::assertNotContains('Stadtthema Suchwort', $texts());
        self::assertContains('Forenthema Suchwort', $texts());
        self::assertStringNotContainsString('Stadtthema', $this->body('/boards/search?q=Suchwort'));
    }

    /** @return iterable<string, array{\Closure(EntityManagerInterface, Ride): array<Ride>}> */
    public static function rideOverviews(): iterable
    {
        yield 'popular' => [static fn (EntityManagerInterface $em): array => static::getContainer()->get(RideRepository::class)->findMostPopularRides()];
        yield 'distance' => [static fn (EntityManagerInterface $em): array => static::getContainer()->get(RideRepository::class)->findLongestDistanceRides()];
        yield 'duration' => [static fn (EntityManagerInterface $em): array => static::getContainer()->get(RideRepository::class)->findLongestDurationRides()];
        yield 'estimated' => [static fn (EntityManagerInterface $em): array => static::getContainer()->get(RideRepository::class)->findEstimatedRides()];
        yield 'by date' => [static fn (EntityManagerInterface $em, Ride $ride): array => static::getContainer()->get(RideRepository::class)->findByDate($ride->getDateTime())];
        yield 'calendar' => [static fn (EntityManagerInterface $em, Ride $ride): array => static::getContainer()->get(RideRepository::class)->findRidesInInterval((clone $ride->getDateTime())->modify('-1 day'), (clone $ride->getDateTime())->modify('+1 day'))];
        yield 'track matching' => [static fn (EntityManagerInterface $em, Ride $ride): array => (new DoctrineCandidateRideFinder($em))->findStartingBetween((clone $ride->getDateTime())->modify('-1 hour'), (clone $ride->getDateTime())->modify('+1 hour'))];
        yield 'region' => [static function (EntityManagerInterface $em, Ride $ride): array {
            $region = $ride->getCity()?->getRegion()?->getParent();
            self::assertInstanceOf(Region::class, $region);

            return static::getContainer()->get(RideRepository::class)->findRidesInRegionInInterval($region);
        }];
        yield 'location of a neighbouring city' => [static function (EntityManagerInterface $em, Ride $ride): array {
            $berlin = $em->getRepository(City::class)->findOneBy(['city' => 'Berlin']);
            $location = (new Location())->setCity($berlin)->setLatitude($ride->getLatitude())->setLongitude($ride->getLongitude());

            return static::getContainer()->get(RideRepository::class)->findRidesForLocation($location);
        }];
    }

    /** @param \Closure(EntityManagerInterface, Ride): array<Ride> $overview */
    #[DataProvider('rideOverviews')]
    public function testRideOverviewsLeaveOutADisabledCity(\Closure $overview): void
    {
        $ride = fn (): Ride => $this->em()->find(Ride::class, $this->ids['{rideId}']);
        $ids = fn (): array => array_map(static fn (Ride $found): ?int => $found->getId(), $overview($this->em(), $ride()));

        self::assertContains($this->ids['{rideId}'], $ids());
        $this->closeCity();
        self::assertNotContains($this->ids['{rideId}'], $ids());
    }

    public function testExampleGalleryAndFeedAttributionLeaveOutADisabledCity(): void
    {
        $photos = fn (): array => array_map(static fn (Photo $photo): ?int => $photo->getId(), static::getContainer()->get(PhotoRepository::class)->findSomePhotos(100));
        $feeds = fn (): array => array_keys(static::getContainer()->get(SocialNetworkProfileRepository::class)->findNetworkIdentifiersByFeedsProfileIds([9101, 9102]));

        self::assertContains($this->ids['{photo}'], $photos());
        self::assertEqualsCanonicalizing([9101, 9102], $feeds());
        $this->closeCity();
        self::assertNotContains($this->ids['{photo}'], $photos());
        self::assertNotSame([], $photos());
        self::assertSame([], $feeds());
    }

    public function testTheTimelineLeavesOutThreadsAndRepliesOfClosedPlaces(): void
    {
        $em = $this->em();

        foreach (['cityThread' => 'Stadtantwort', 'boardThread' => 'Forenantwort'] as $slug => $text) {
            $thread = $em->getRepository(Thread::class)->findOneBy(['slug' => $this->ids['{' . $slug . '}']]);
            self::assertInstanceOf(Thread::class, $thread);
            $em->persist((new Post())->setUser($this->user(self::OWNER))->setText($text)->setThread($thread));
        }

        $em->flush();
        $em->clear();
        $texts = static fn (): array => [
            ...array_map(static fn (Post $post): ?string => $post->getText(), static::getContainer()->get(PostRepository::class)->findForTimelineThreadPostCollector()),
            ...array_map(static fn (Thread $thread): ?string => $thread->getTitle(), static::getContainer()->get(ThreadRepository::class)->findForTimelineThreadCollector()),
        ];
        $expected = ['Stadtantwort', 'Forenantwort', 'Stadtthema', 'Forenthema'];
        self::assertSame($expected, array_values(array_intersect($expected, $texts())));

        $this->closeCity();
        self::assertSame(['Forenantwort', 'Forenthema'], array_values(array_intersect($expected, $texts())));
        $this->closeBoard();
        self::assertSame([], array_intersect($expected, $texts()));
    }

    public function testAPhotoDownloadFollowsTheSameRule(): void
    {
        $this->user(self::OTHER)->setRoles(['ROLE_USER', 'ROLE_PHOTO_DOWNLOAD']);
        $this->em()->flush();
        $this->loginAs($this->client, self::OTHER);
        $file = static::getContainer()->getParameter('upload_destination.photo') . '/hamburg_ride_001.jpg';
        $created = !is_file($file);

        if ($created) {
            (new Filesystem())->dumpFile($file, 'jpg');
        }

        try {
            self::assertSame(200, $this->statusOf('/photo/{photo}/download'));
            $this->closeCity();
            self::assertSame(404, $this->statusOf('/photo/{photo}/download'));
        } finally {
            if ($created) {
                unlink($file);
            }
        }
    }

    public function testTheUploadReviewOffersNoRideOfADisabledCity(): void
    {
        $candidate = function (): TrackImportCandidate {
            $ride = $this->em()->find(Ride::class, $this->ids['{rideId}']);
            self::assertInstanceOf(Ride::class, $ride);

            return (new TrackImportCandidate())
                ->setUser($this->user(self::OWNER))
                ->setRide($ride)
                ->setStartDateTime(clone $ride->getDateTime())
                ->setElapsedTime(3600)
                ->setStartCoord(new Coord((float) $ride->getLatitude(), (float) $ride->getLongitude()))
                ->setEndCoord(new Coord((float) $ride->getLatitude(), (float) $ride->getLongitude()))
                ->setTrackFilename('fehlt.gpx');
        };
        $assembler = static::getContainer()->get(TrackReviewAssembler::class);

        $open = $assembler->item($candidate(), $this->user(self::OWNER));
        self::assertTrue($open->isMatched());
        self::assertSame($this->ids['{rideId}'], $open->preselectedRide()?->getId());

        $this->closeCity();
        $closed = $candidate();
        $item = $assembler->item($closed, $this->user(self::OWNER));
        self::assertFalse($item->isMatched());
        self::assertNull($item->preselectedRide());
        self::assertNotContains($this->ids['{rideId}'], array_map(static fn (Ride $ride): ?int => $ride->getId(), $item->rideChoices));

        $this->expectExceptionMessage('The city of the ride takes no tracks.');
        static::getContainer()->get(FileTrackImporterInterface::class)->importCandidate($closed);
    }

    public function testMatchedUploadsOfADisabledCityCountAsUnresolved(): void
    {
        $ride = $this->em()->find(Ride::class, $this->ids['{rideId}']);
        self::assertInstanceOf(Ride::class, $ride);
        $owner = $this->user(self::OWNER);
        $repository = static::getContainer()->get(TrackImportCandidateRepository::class);
        $before = $repository->countReviewableUploads($owner);
        $candidate = (new TrackImportCandidate())
            ->setUser($owner)
            ->setRide($ride)
            ->setActivityId(987654321)
            ->setName('Fahrt')
            ->setDistance(10.0)
            ->setType('Ride')
            ->setSource(TrackImportCandidate::CANDIDATE_SOURCE_UPLOAD)
            ->setStartDateTime(clone $ride->getDateTime())
            ->setElapsedTime(3600)
            ->setStartCoord(new Coord(53.5, 10.0))
            ->setEndCoord(new Coord(53.5, 10.0))
            ->setPolyline('')
            ->setTrackFilename('fehlt.gpx');
        $this->em()->persist($candidate);
        $this->em()->flush();

        self::assertSame(['matched' => $before['matched'] + 1, 'unresolved' => $before['unresolved']], $repository->countReviewableUploads($owner));
        self::assertContains($candidate, $repository->findMatchedUploadCandidatesForUser($owner));
        self::assertNotContains($candidate, $repository->findParkedUploadCandidatesForUser($owner));

        $this->closeCity();
        $owner = $this->user(self::OWNER);
        $ids = static fn (array $candidates): array => array_map(static fn (TrackImportCandidate $c): int => $c->getId(), $candidates);
        self::assertNotContains($candidate->getId(), $ids($repository->findMatchedUploadCandidatesForUser($owner)));
        self::assertContains($candidate->getId(), $ids($repository->findParkedUploadCandidatesForUser($owner)));
        self::assertContains($candidate->getId(), $ids($repository->findReviewableUploadsQuery($owner)->getResult()));
        self::assertSame($before['matched'] + $before['unresolved'] + 1, array_sum($repository->countReviewableUploads($owner)));
        self::assertGreaterThan($before['unresolved'], $repository->countReviewableUploads($owner)['unresolved']);
    }

    public function testASubscriptionToAClosedThreadNamesNoTitle(): void
    {
        $em = $this->em();

        foreach (['cityThread', 'boardThread'] as $slug) {
            $thread = $em->getRepository(Thread::class)->findOneBy(['slug' => $this->ids['{' . $slug . '}']]);
            $em->persist((new ForumSubscription())->setUser($this->user(self::OTHER))->setThread($thread));
        }

        $em->flush();
        $em->clear();
        $this->loginAs($this->client, self::OTHER);
        $this->client->getCookieJar()->set(new Cookie(DesignChoice::COOKIE, DesignChoice::V2));
        self::assertStringContainsString('Stadtthema', $this->body('/forum/subscriptions'));

        $em->getConnection()->executeStatement('UPDATE thread SET enabled = false WHERE slug = ?', [$this->ids['{boardThread}']]);
        $this->closeCity();

        foreach ([DesignChoice::V1, DesignChoice::V2] as $design) {
            $this->client->getCookieJar()->set(new Cookie(DesignChoice::COOKIE, $design));
            $page = $this->body('/forum/subscriptions');
            self::assertSame(DesignChoice::V2 === $design, str_contains($page, 'cm-v2'));
            self::assertStringNotContainsString('Stadtthema', $page);
            self::assertStringNotContainsString('Forenthema', $page);
            self::assertStringNotContainsString((string) $this->ids['{boardThread}'], $page);
            self::assertStringNotContainsString((string) $this->ids['{cityThread}'], $page);
            self::assertSame(2, substr_count($page, 'Zurückgezogenes Thema'));
        }

        self::assertSame(404, $this->statusOf('/forum/subscribe/thread/{boardThread}', 'POST'));
        self::assertSame(404, $this->statusOf('/forum/subscribe/thread/{cityThread}', 'POST'));

        // Beenden laesst es sich weiter.
        $crawler = $this->client->request('GET', '/forum/subscriptions');
        $this->client->submit($crawler->selectButton('Beenden')->first()->form());
        self::assertResponseRedirects();
        $em->clear();
        self::assertCount(1, $em->getRepository(ForumSubscription::class)->findBy(['user' => $this->user(self::OTHER)]));
    }

    public function testTheAdministrationSeesNoBrokenImagesOfADisabledCity(): void
    {
        $this->hamburg()->setImageName('stadtbild.jpg');
        $this->em()->find(Ride::class, $this->ids['{rideId}'])?->setImageName('tourbild.jpg');
        $this->em()->flush();
        $this->em()->clear();
        $this->loginAs($this->client, self::ADMIN);
        $pages = ['/hamburg' => 'city_image_wide', '/hamburg/{ride}/socialpreview' => 'ride_photo_preview'];

        foreach ([true, false] as $open) {
            foreach ([DesignChoice::V1, DesignChoice::V2] as $design) {
                $this->client->getCookieJar()->set(new Cookie(DesignChoice::COOKIE, $design));

                foreach ($pages as $page => $filter) {
                    self::assertSame($open, str_contains($this->body($page), $filter), $design . ' ' . $page);
                }
            }

            $this->closeCity();
        }
    }

    public function testTheForumOverviewLeavesOutAWithdrawnLastThread(): void
    {
        $em = $this->em();
        $thread = $em->getRepository(Thread::class)->findOneBy(['slug' => $this->ids['{boardThread}']]);
        $em->getRepository(Board::class)->findOneBy(['slug' => 'eigenes-forum'])?->setLastThread($thread);
        $em->flush();
        $em->clear();

        $shown = function (): array {
            return array_map(function (string $design): bool {
                $this->client->getCookieJar()->set(new Cookie(DesignChoice::COOKIE, $design));

                $page = $this->body('/boards/overview');
                self::assertSame(DesignChoice::V2 === $design, str_contains($page, 'cm-v2'));

                return str_contains($page, (string) $this->ids['{boardThread}']);
            }, [DesignChoice::V1, DesignChoice::V2]);
        };

        self::assertSame([true, true], $shown());
        $em->getConnection()->executeStatement('UPDATE thread SET enabled = false WHERE slug = ?', [$this->ids['{boardThread}']]);
        $em->clear();
        self::assertSame([false, false], $shown());
    }

    /** Objekt und Abfrage muessen dieselbe Antwort geben. */
    #[DataProvider('contentClasses')]
    public function testConditionAndObjectAgree(string $class): void
    {
        $compare = function () use ($class): array {
            $all = $this->em()->createQueryBuilder()->select('x')->from($class, 'x')->getQuery()->getResult();
            $id = static fn (object $content): ?int => $content->getId();
            $byObject = array_map($id, array_values(array_filter($all, ContentPlace::isOpen(...))));
            $byQuery = array_map($id, $this->em()->createQueryBuilder()->select('x')->from($class, 'x')->where(ContentPlace::openCondition($class, 'x'))->getQuery()->getResult());
            self::assertEqualsCanonicalizing($byObject, $byQuery);

            return $byQuery;
        };

        $before = \count($compare());
        $this->closeCity();
        $this->closeBoard();
        self::assertLessThan($before, \count($compare()));
    }

    /** @return iterable<string, array{class-string}> */
    public static function contentClasses(): iterable
    {
        foreach ([City::class, Board::class, Ride::class, CityCycle::class, Photo::class, Post::class, Thread::class, Track::class, Subride::class, SocialNetworkProfile::class] as $class) {
            yield $class => [$class];
        }
    }
}
