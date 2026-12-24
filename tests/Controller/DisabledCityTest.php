<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Entity\City;
use App\Entity\CityCycle;
use App\Entity\Location;
use App\Entity\Photo;
use App\Entity\Post;
use App\Entity\Ride;
use App\Entity\RideEstimate;
use App\Entity\SocialNetworkProfile;
use App\Entity\Thread;
use App\Entity\Track;
use App\Mcp\Tool\RideListTool;
use App\Repository\SocialNetworkProfileRepository;
use App\Security\ServiceToken\ServiceToken;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Eine abgeschaltete Stadt gibt es fuer Besucher nicht mehr. Die Administration
 * und die eigenen Dienste erreichen sie weiter. Transaktions-isoliert.
 */
class DisabledCityTest extends AbstractControllerTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em()->getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $connection = $this->em()->getConnection();

        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        }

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

    private function disableHamburg(): void
    {
        $this->hamburg()->setEnabled(false);
        $this->em()->flush();
        $this->em()->clear();
    }

    /** @return iterable<string, array{string}> */
    public static function cityPages(): iterable
    {
        foreach (['/list', '/listthreads', '/tracks', '/jahr', '/routen', '/widget', '/locations', '/galleries'] as $path) {
            yield '/hamburg' . $path => ['/hamburg' . $path];
        }

        foreach (['/api/hamburg', '/api/hamburg/current', '/api/hamburg/cycles', '/api/hamburg/location', '/api/hamburg/socialnetwork-profiles', '/api/cycles?citySlug=hamburg', '/api/ride?citySlug=hamburg&extended=true'] as $path) {
            yield $path => [$path];
        }
    }

    #[DataProvider('cityPages')]
    public function testVisitorsGetNotFound(string $path): void
    {
        $this->client->request('GET', $path);
        self::assertNotSame(404, $this->client->getResponse()->getStatusCode(), 'Vorher gibt es die Seite.');

        $this->disableHamburg();

        $this->client->request('GET', $path);
        self::assertResponseStatusCodeSame(404);
    }

    /** Ohne Vorabaufruf: Die Stadtseite braucht PostGIS, die Absage nicht. */
    public function testTheCityPageIsNotFound(): void
    {
        $this->disableHamburg();

        $this->client->request('GET', '/hamburg');
        self::assertResponseStatusCodeSame(404);
    }

    public function testRegularAccountsGetNotFoundAdministratorsDoNot(): void
    {
        $this->disableHamburg();

        $this->loginAs($this->client, 'testuser@criticalmass.in');
        $this->client->request('GET', '/hamburg/list');
        self::assertResponseStatusCodeSame(404);

        $this->loginAs($this->client, 'admin@criticalmass.in');
        $this->client->request('GET', '/hamburg/list');
        self::assertResponseIsSuccessful();
    }

    public function testAnOwnServiceEnablesTheCityAgain(): void
    {
        $this->disableHamburg();

        $this->client->request('POST', '/api/hamburg/enabled', [], [], [
            'HTTP_' . strtoupper(str_replace('-', '_', ServiceToken::HEADER)) => 'test-service-token',
            'CONTENT_TYPE' => 'application/json',
        ], '{"enabled":true}');
        self::assertResponseIsSuccessful();

        $this->client->request('GET', '/hamburg/list');
        self::assertResponseIsSuccessful();
    }

    public function testCyclesOfADisabledCityAreNotListed(): void
    {
        $names = function (): array {
            $this->client->request('GET', '/api/cycles');
            self::assertResponseIsSuccessful();

            return array_column(array_column(json_decode((string) $this->client->getResponse()->getContent(), true), 'city'), 'name');
        };

        self::assertContains('Hamburg', $names());
        $this->disableHamburg();
        self::assertNotContains('Hamburg', $names());
    }

    public function testCyclePagesOfADisabledCityAreNotFound(): void
    {
        $cycle = $this->em()->getRepository(CityCycle::class)->findOneBy(['city' => $this->hamburg()]);
        self::assertInstanceOf(CityCycle::class, $cycle);
        $path = sprintf('/hamburg/cycles/%d/', $cycle->getId());

        $this->loginAs($this->client, 'testuser@criticalmass.in');

        foreach (['list', 'edit', 'execute'] as $action) {
            $this->client->request('GET', $path . $action);
            self::assertResponseIsSuccessful($action);
        }

        $this->disableHamburg();

        // Es zaehlt die Stadt des Zyklus, nicht die in der Adresse.
        foreach ([$path, str_replace('hamburg', 'berlin', $path)] as $base) {
            foreach (['GET' => ['list', 'edit', 'execute'], 'POST' => ['edit', 'execute', 'execute-persist', 'disable']] as $method => $actions) {
                foreach ($actions as $action) {
                    $this->client->request($method, $base . $action);
                    self::assertResponseStatusCodeSame(404, $method . ' ' . $base . $action);
                }
            }
        }

        $this->loginAs($this->client, 'admin@criticalmass.in');
        $this->client->request('GET', $path . 'edit');
        self::assertResponseIsSuccessful();
    }

    public function testLocationPagesOfADisabledCityAreNotFound(): void
    {
        $location = (new Location())->setCity($this->hamburg())->setTitle('Treffpunkt')->setSlug('treffpunkt-test')->setLatitude(53.5)->setLongitude(10.0);
        $this->em()->persist($location);
        $this->em()->flush();

        // Nur die API vorab: Die Ortsseite braucht PostGIS, die Absage nicht.
        $this->client->request('GET', '/api/hamburg/location/treffpunkt-test');
        self::assertResponseIsSuccessful();

        $this->disableHamburg();

        foreach (['/hamburg/location/treffpunkt-test', '/api/hamburg/location/treffpunkt-test'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(404, $path);
        }
    }

    public function testRidesOfADisabledCityAreNotListed(): void
    {
        $ride = $this->em()->getRepository(Ride::class)->findOneBy(['city' => $this->hamburg()]);
        self::assertInstanceOf(Ride::class, $ride);
        $ride->setDescription('Hinweistext');
        $this->hamburg()->setDescription('Stadttext');
        $this->em()->flush();
        $this->em()->clear();

        $content = function (string $query, array $server = []): string {
            $this->client->request('GET', '/api/ride?extended=true&size=500' . $query, [], [], $server);
            self::assertResponseIsSuccessful();

            return (string) $this->client->getResponse()->getContent();
        };

        self::assertStringContainsString('Hinweistext', $content(''));
        $this->disableHamburg();

        foreach (['', '&includeDisabledCities=true'] as $query) {
            self::assertStringNotContainsString('Hinweistext', $content($query));
            self::assertStringNotContainsString('Stadttext', $content($query));
            self::assertNotSame('[]', $content($query), 'Andere Staedte bleiben.');
        }

        $service = ['HTTP_' . strtoupper(str_replace('-', '_', ServiceToken::HEADER)) => 'test-service-token'];
        self::assertStringContainsString('Hinweistext', $content('&citySlug=hamburg', $service));
    }

    public function testMcpRideListLeavesOutDisabledCities(): void
    {
        $tool = static::getContainer()->get(RideListTool::class);
        $rides = static fn (array $arguments): array => json_decode($tool->call($arguments), true);

        self::assertNotSame([], $rides(['citySlug' => 'hamburg']));
        $this->disableHamburg();
        self::assertSame([], $rides(['citySlug' => 'hamburg']));
        self::assertSame([], $rides(['citySlug' => 'hamburg', 'includeDisabledCities' => true]));
        self::assertNotSame([], $rides(['size' => 500]));
    }

    public function testProfilesOfADisabledCityAreNotListed(): void
    {
        $ids = function (): array {
            $this->client->request('GET', '/api/socialnetwork-profiles?size=1000');
            self::assertResponseIsSuccessful();

            return array_column(json_decode((string) $this->client->getResponse()->getContent(), true)['data'], 'id');
        };

        $profile = $this->em()->getRepository(SocialNetworkProfile::class)->findOneBy(['city' => $this->hamburg(), 'enabled' => true]);
        self::assertInstanceOf(SocialNetworkProfile::class, $profile);
        $id = $profile->getId();

        self::assertContains($id, $ids());
        $this->disableHamburg();
        self::assertNotContains($id, $ids());
    }

    public function testSearchPrefetchLeavesOutRidesOfADisabledCity(): void
    {
        $ride = (new Ride())
            ->setCity($this->hamburg())
            ->setTitle('Vorschlagstour')
            ->setDateTime(new \DateTime('+3 days'));
        $this->em()->persist($ride);
        $this->em()->flush();

        $this->client->request('GET', '/search/prefetch');
        self::assertStringContainsString('Vorschlagstour', (string) $this->client->getResponse()->getContent());

        $this->disableHamburg();

        $this->client->request('GET', '/search/prefetch');
        self::assertStringNotContainsString('Vorschlagstour', (string) $this->client->getResponse()->getContent());
    }

    /** @return iterable<string, array{class-string, string, \Closure(object): ?City}> */
    public static function timelineQueries(): iterable
    {
        yield 'edited cities' => [City::class, 'findForTimelineCityEditCollector', static fn (City $city): City => $city];
        yield 'created cities' => [City::class, 'findForTimelineCityCreatedCollector', static fn (City $city): City => $city];
        yield 'rides' => [Ride::class, 'findForTimelineRideEditCollector', static fn (Ride $ride): ?City => $ride->getCity()];
        yield 'tracks' => [Track::class, 'findForTimelineRideTrackCollector', static fn (Track $track): ?City => $track->getRide()?->getCity()];
        yield 'photos' => [Photo::class, 'findForTimelineRidePhotoCollector', static fn (Photo $photo): ?City => $photo->getRide()?->getCity()];
        yield 'estimates' => [RideEstimate::class, 'findForTimelineRideParticipationEstimateCollector', static fn (RideEstimate $estimate): ?City => $estimate->getRide()?->getCity()];
        yield 'threads' => [Thread::class, 'findForTimelineThreadCollector', static fn (Thread $thread): ?City => $thread->getCity()];
        yield 'thread posts' => [Post::class, 'findForTimelineThreadPostCollector', static fn (Post $post): ?City => $post->getThread()?->getCity()];
        yield 'ride comments' => [Post::class, 'findForTimelineRideCommentCollector', static fn (Post $post): ?City => $post->getRide()?->getCity()];
        yield 'photo comments' => [Post::class, 'findForTimelinePhotoCommentCollector', static fn (Post $post): ?City => $post->getPhoto()?->getRide()?->getCity()];
    }

    /**
     * @param class-string             $class
     * @param \Closure(object): ?City $cityOf
     */
    #[DataProvider('timelineQueries')]
    public function testTimelineLeavesOutDisabledCities(string $class, string $method, \Closure $cityOf): void
    {
        $this->prepareTimeline();

        $cities = fn (): array => array_map(static fn (object $entity): ?string => $cityOf($entity)?->getCity(), $this->em()->getRepository($class)->$method());

        self::assertContains('Hamburg', $cities());

        $before = array_filter($cities(), static fn (?string $city): bool => 'Hamburg' !== $city);
        $this->disableHamburg();

        self::assertEqualsCanonicalizing(array_values($before), $cities(), 'Alles andere bleibt, auch Eintraege ohne Stadt.');
    }

    /** Je Abfrage mindestens ein Eintrag aus Hamburg. */
    private function prepareTimeline(): void
    {
        $em = $this->em();
        $hamburg = $this->hamburg();
        $user = $this->getUser('testuser@criticalmass.in');
        $name = $this->dataName();

        if ('edited cities' === $name || 'created cities' === $name) {
            $hamburg->setUser($user);
            $hamburg->setUpdatedAt('edited cities' === $name ? new \DateTime() : null);
        }

        $ride = $em->getRepository(Ride::class)->findOneBy(['city' => $hamburg]);
        self::assertInstanceOf(Ride::class, $ride);
        $ride->setUpdatedAt(new \DateTime());

        $em->persist((new RideEstimate())->setRide($ride)->setUser($user)->setEstimatedParticipants(42));

        $photo = $em->getRepository(Photo::class)->findOneBy(['imageName' => 'hamburg_ride_001.jpg']);
        self::assertInstanceOf(Photo::class, $photo);

        $first = (new Post())->setUser($user)->setText('Thema');
        $thread = (new Thread())->setCity($hamburg)->setTitle('Thema')->setSlug('thema-' . uniqid())->setFirstPost($first)->setLastPost($first);
        $first->setThread($thread);
        $em->persist($first);
        $em->persist($thread);
        $em->persist((new Post())->setUser($user)->setText('Antwort')->setThread($thread));
        $em->persist((new Post())->setUser($user)->setText('Zur Tour')->setRide($ride));
        $em->persist((new Post())->setUser($user)->setText('Zum Foto')->setPhoto($photo));

        $em->flush();
        $em->clear();
    }

    public function testFeedItemsOfDisabledProfilesAndCitiesAreNotAttributed(): void
    {
        $repository = $this->em()->getRepository(SocialNetworkProfile::class);
        self::assertInstanceOf(SocialNetworkProfileRepository::class, $repository);
        $profile = $repository->findOneBy(['city' => $this->hamburg(), 'feedsProfileId' => 9001]);
        self::assertInstanceOf(SocialNetworkProfile::class, $profile);
        self::assertArrayHasKey(9001, $repository->findNetworkIdentifiersByFeedsProfileIds([9001]));

        $profile->setEnabled(false);
        $this->em()->flush();
        self::assertSame([], $repository->findNetworkIdentifiersByFeedsProfileIds([9001]));

        $profile->setEnabled(true);
        $this->em()->flush();
        $this->disableHamburg();
        self::assertSame([], $repository->findNetworkIdentifiersByFeedsProfileIds([9001]));
    }
}
