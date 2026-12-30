<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Controller\StatusPostController;
use App\Criticalmass\Timeline\Collector\StatusPostCollector;
use App\Criticalmass\Timeline\Item\StatusPostItem;
use App\Entity\City;
use App\Entity\CitySlug;
use App\Entity\Post;
use App\Entity\Ride;
use App\Enum\PostKindEnum;
use App\Repository\PostRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Statusbeitraege aus allen Staedten, die einer Person und in der Timeline.
 */
class StatusFeedControllerTest extends AbstractControllerTestCase
{
    private const string AUTHOR = 'cyclist@criticalmass.in';
    private const string OTHER = 'testuser@criticalmass.in';

    /** @var list<int> */
    private array $createdCityIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $_ENV['FEATURE_STATUS_POSTS'] = 'true';
    }

    protected function tearDown(): void
    {
        unset($_ENV['FEATURE_STATUS_POSTS']);

        $connection = static::getContainer()->get('doctrine')->getConnection();

        foreach ($this->createdCityIds as $cityId) {
            $connection->executeStatement('DELETE FROM post WHERE city_id = ?', [$cityId]);
            $connection->executeStatement('UPDATE city SET main_slug_id = NULL WHERE id = ?', [$cityId]);
            $connection->executeStatement('DELETE FROM cityslug WHERE city_id = ?', [$cityId]);
            $connection->executeStatement('DELETE FROM city WHERE id = ?', [$cityId]);
        }

        $this->createdCityIds = [];

        parent::tearDown();
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }

    private function hamburg(): City
    {
        return $this->em()->getRepository(City::class)
            ->createQueryBuilder('c')
            ->join('c.mainSlug', 'cs')
            ->where('cs.slug = :slug')
            ->setParameter('slug', 'hamburg')
            ->getQuery()
            ->getSingleResult();
    }

    private function createPost(string $text, string $email = self::AUTHOR, ?City $city = null, PostKindEnum $kind = PostKindEnum::STATUS, bool $enabled = true, ?\DateTime $dateTime = null): Post
    {
        $post = (new Post())
            ->setCity($city ?? $this->hamburg())
            ->setUser($this->getUser($email))
            ->setKind($kind)
            ->setEnabled($enabled)
            ->setText($text);

        if (null !== $dateTime) {
            $post->setDateTime($dateTime);
        }

        $this->em()->persist($post);
        $this->em()->flush();

        return $post;
    }

    private function createCity(string $citySlug, bool $enabled = true): City
    {
        $em = $this->em();

        $slug = (new CitySlug())->setSlug(strtolower($citySlug));
        // Einige Setter von City sind auf Interfaces getypt; deshalb keine Kette.
        $city = new City();
        $city->setCity($citySlug);
        $city->setTitle('Critical Mass ' . $citySlug);
        $city->setLatitude(53.5);
        $city->setLongitude(10.0);
        $city->setRegion($this->hamburg()->getRegion());
        $city->setTimezone('Europe/Berlin');
        $city->setEnabled($enabled);
        $city->setMainSlug($slug);
        $city->addSlug($slug);
        $slug->setCity($city);
        $em->persist($slug);
        $em->persist($city);
        $em->flush();
        $this->createdCityIds[] = (int) $city->getId();

        return $city;
    }

    public function testSwitchedOffBothPagesAreMissing(): void
    {
        $_ENV['FEATURE_STATUS_POSTS'] = 'false';

        $client = static::createClient();

        $client->request('GET', '/beitraege');
        self::assertResponseStatusCodeSame(404);

        $client->request('GET', '/beitraege/cyclist');
        self::assertResponseStatusCodeSame(404);

        $crawler = $client->request('GET', '/hamburg');
        self::assertCount(0, $crawler->filter('a[href="/beitraege"]'));
    }

    public function testTheMenuLinksTheFeed(): void
    {
        $client = static::createClient();

        $crawler = $client->request('GET', '/hamburg');

        self::assertGreaterThan(0, $crawler->filter('a[href="/beitraege"]')->count());
    }

    public function testTheFeedShowsStatusPostsOnly(): void
    {
        $client = static::createClient();
        $run = uniqid();

        $status = $this->createPost('Status ' . $run);
        $this->createPost('Kommentar ' . $run, kind: PostKindEnum::COMMENT);
        $this->createPost('Zurueckgezogen ' . $run, enabled: false);

        $crawler = $client->request('GET', '/beitraege');

        self::assertResponseIsSuccessful();
        $text = $crawler->filter('.post-list')->text();
        self::assertStringContainsString('Status ' . $run, $text);
        self::assertStringNotContainsString('Kommentar ' . $run, $text);
        self::assertStringNotContainsString('Zurueckgezogen ' . $run, $text);

        // Ausserhalb der Stadtseite steht dabei, woher der Beitrag kommt.
        self::assertStringContainsString('über', $crawler->filter(sprintf('#post-%d', $status->getId()))->text());
    }

    public function testPostsFromDisabledCitiesStayHidden(): void
    {
        $client = static::createClient();
        $city = $this->createCity('abgeschaltet-' . uniqid(), enabled: false);

        $text = 'Aus einer abgeschalteten Stadt ' . uniqid();
        $this->createPost($text, city: $city);

        $crawler = $client->request('GET', '/beitraege');

        self::assertStringNotContainsString($text, $crawler->filter('body')->text());
    }

    public function testTheUserPageShowsOnlyThatPersonsPosts(): void
    {
        $client = static::createClient();
        $run = uniqid();

        $this->createPost('Von cyclist ' . $run);
        $this->createPost('Von testuser ' . $run, self::OTHER);

        $crawler = $client->request('GET', '/beitraege/cyclist');
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex');

        self::assertResponseIsSuccessful();
        $text = $crawler->filter('.post-list')->text();
        self::assertStringContainsString('Von cyclist ' . $run, $text);
        self::assertStringNotContainsString('Von testuser ' . $run, $text);
    }

    public function testNewsShowNoPostsOlderThanAYear(): void
    {
        $client = static::createClient();
        $run = uniqid();

        // Eigene Stadt: Die Stadtseite zeigt nur die juengsten Beitraege, in Hamburg liegen viele.
        $city = $this->createCity('Archivstadt-' . $run);
        $old = $this->createPost('Alt ' . $run, city: $city, dateTime: new \DateTime('-366 days'));
        $this->createPost('Noch neu ' . $run, city: $city, dateTime: new \DateTime('-364 days'));

        $statusPosts = static::getContainer()->get(PostRepository::class)->queryStatusPosts()->getResult();
        $texts = array_map(static fn (Post $post): ?string => $post->getText(), $statusPosts);
        self::assertContains('Noch neu ' . $run, $texts);
        self::assertNotContains('Alt ' . $run, $texts);

        $text = $client->request('GET', '/' . $city->getMainSlugString())->filter('.post-list')->text();
        self::assertStringContainsString('Noch neu ' . $run, $text);
        self::assertStringNotContainsString('Alt ' . $run, $text);

        // Auf der Seite der Person bleibt der Beitrag erreichbar.
        $personal = static::getContainer()->get(PostRepository::class)->queryStatusPosts($old->getUser())->getResult();
        self::assertContains('Alt ' . $run, array_map(static fn (Post $post): ?string => $post->getText(), $personal));
    }

    public function testAuthorNamesOfStatusPostsLeadToTheirPosts(): void
    {
        $client = static::createClient();
        $post = $this->createPost('Mit Namen ' . uniqid());

        $crawler = $client->request('GET', '/beitraege');

        self::assertCount(1, $crawler->filter(sprintf('#post-%d a[href="/beitraege/cyclist"]', $post->getId())));
    }

    public function testTheFeedIsPaginated(): void
    {
        $client = static::createClient();
        $run = uniqid();

        for ($i = 1; $i <= StatusPostController::POSTS_PER_PAGE + 1; ++$i) {
            $this->createPost(sprintf('Seite %s/%02d', $run, $i));
        }

        $crawler = $client->request('GET', '/beitraege');
        self::assertCount(StatusPostController::POSTS_PER_PAGE, $crawler->filter('.post-list .forum-post'));
        self::assertGreaterThan(0, $crawler->filter('a[href*="page=2"]')->count());

        $crawler = $client->request('GET', '/beitraege?page=2');
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $crawler->filter('.post-list .forum-post')->count());
    }

    public function testTheTimelinePicksUpStatusPosts(): void
    {
        static::createClient();
        $post = $this->createPost('Fuer die Timeline ' . uniqid());

        $collector = static::getContainer()->get(StatusPostCollector::class);
        $collector->setDateRange(new \DateTime('-1 day'), new \DateTime('+1 day'))->execute();

        $items = array_filter(
            $collector->getItems(),
            fn($item) => $item instanceof StatusPostItem && $item->getPost()->getId() === $post->getId()
        );
        self::assertCount(1, $items);

        $html = static::getContainer()->get('twig')->render('Timeline/Items/statusPost.html.twig', ['item' => array_values($items)[0]]);
        self::assertStringContainsString((string) $post->getText(), $html);
        self::assertStringContainsString(sprintf('#post-%d', $post->getId()), $html);
    }

    public function testRideCommentsAreNoStatusPosts(): void
    {
        static::createClient();
        $ride = $this->em()->getRepository(Ride::class)->findOneBy([]);

        $post = (new Post())
            ->setRide($ride)
            ->setUser($this->getUser(self::AUTHOR))
            ->setText('Tourkommentar ' . uniqid());
        $this->em()->persist($post);
        $this->em()->flush();

        $collector = static::getContainer()->get(StatusPostCollector::class);
        $collector->setDateRange(new \DateTime('-1 day'), new \DateTime('+1 day'))->execute();

        foreach ($collector->getItems() as $item) {
            self::assertNotSame($post->getId(), $item->getPost()->getId());
        }
    }
}
