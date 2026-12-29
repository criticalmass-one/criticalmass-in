<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Criticalmass\Router\ObjectRouterInterface;
use App\Criticalmass\TextParser\TextLength;
use App\Entity\Board;
use App\Entity\Photo;
use App\Entity\Post;
use App\Entity\Ride;
use App\Entity\Thread;
use App\Enum\PostKindEnum;
use PHPUnit\Framework\Attributes\DataProvider;

class PostControllerTest extends AbstractControllerTestCase
{
    private ?int $createdThreadId = null;

    protected function tearDown(): void
    {
        if (null !== $this->createdThreadId) {
            $connection = static::getContainer()->get('doctrine')->getConnection();
            $connection->executeStatement('UPDATE thread SET firstpost_id = NULL, lastpost_id = NULL WHERE id = ?', [$this->createdThreadId]);
            $connection->executeStatement('DELETE FROM post WHERE thread_id = ?', [$this->createdThreadId]);
            $connection->executeStatement('DELETE FROM thread WHERE id = ?', [$this->createdThreadId]);
            $this->createdThreadId = null;
        }

        parent::tearDown();
    }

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

    public function testWriteRidePostFormAccessible(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $ride = $this->getFirstRideForCity('hamburg');
        $this->assertNotNull($ride, 'Hamburg ride fixture should exist');

        $client->request('GET', sprintf('/post/write/ride/%d', $ride->getId()));

        $this->assertEquals(200, $client->getResponse()->getStatusCode());
    }

    public function testWriteRidePostRedirectsWithoutLogin(): void
    {
        $client = static::createClient();

        $ride = $this->getFirstRideForCity('hamburg');
        $this->assertNotNull($ride, 'Hamburg ride fixture should exist');

        $client->request('GET', sprintf('/post/write/ride/%d', $ride->getId()));

        $this->assertEquals(302, $client->getResponse()->getStatusCode());
    }

    public function testSubmitRidePostRedirects(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $ride = $this->getFirstRideForCity('hamburg');
        $this->assertNotNull($ride, 'Hamburg ride fixture should exist');

        $crawler = $client->request('GET', sprintf('/post/write/ride/%d', $ride->getId()));

        $form = $crawler->selectButton('Speichern')->form();
        $form['post[text]'] = 'Tolle Tour, hat Spaß gemacht!';

        $client->submit($form);

        $this->assertEquals(302, $client->getResponse()->getStatusCode());
    }

    public function testRidePostExistsInDatabase(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $ride = $this->getFirstRideForCity('hamburg');
        $this->assertNotNull($ride, 'Hamburg ride fixture should exist');
        $rideId = $ride->getId();

        $crawler = $client->request('GET', sprintf('/post/write/ride/%d', $rideId));

        $form = $crawler->selectButton('Speichern')->form();
        $form['post[text]'] = 'Einzigartiger Testkommentar 12345';

        $client->submit($form);

        $em = static::getContainer()->get('doctrine')->getManager();
        $post = $em->getRepository(Post::class)->findOneBy(['text' => 'Einzigartiger Testkommentar 12345']);

        $this->assertNotNull($post, 'Post should exist in database after submission');
        $this->assertNotNull($post->getRide(), 'Post should be associated with a ride');
        $this->assertSame(PostKindEnum::COMMENT, $post->getKind(), 'Comments on a ride stay comments');
    }

    public function testSubmitEmptyRidePostShowsFailurePage(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $ride = $this->getFirstRideForCity('hamburg');
        $this->assertNotNull($ride, 'Hamburg ride fixture should exist');

        $crawler = $client->request('GET', sprintf('/post/write/ride/%d', $ride->getId()));

        $form = $crawler->selectButton('Speichern')->form();
        $form['post[text]'] = '';

        $client->submit($form);

        $this->assertEquals(200, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('gar keinen Kommentar', $client->getResponse()->getContent());
    }

    private function countPosts(string $text): int
    {
        return static::getContainer()->get('doctrine')->getManager()->getRepository(Post::class)->count(['text' => $text]);
    }

    public function testTooLongRidePostIsRejectedWithItsText(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $ride = $this->getFirstRideForCity('hamburg');
        $this->assertNotNull($ride, 'Hamburg ride fixture should exist');

        $crawler = $client->request('GET', sprintf('/post/write/ride/%d', $ride->getId()));
        $this->assertSame((string) TextLength::POST, $crawler->filter('textarea[name="post[text]"]')->attr('maxlength'));

        $text = uniqid('Lang ') . str_repeat('a', TextLength::POST);
        $form = $crawler->selectButton('Speichern')->form();
        $form['post[text]'] = $text;

        $crawler = $client->submit($form);

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Der Text ist zu lang', (string) $client->getResponse()->getContent());
        $this->assertSame($text, $crawler->filter('textarea[name="post[text]"]')->text(null, false));
        $this->assertSame(0, $this->countPosts($text));
    }

    public function testRidePostsAreThrottled(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $ride = $this->getFirstRideForCity('hamburg');
        $this->assertNotNull($ride, 'Hamburg ride fixture should exist');

        $text = 'Ein Kommentar zu viel ' . uniqid();
        $crawler = $client->request('GET', sprintf('/post/write/ride/%d', $ride->getId()));
        $form = $crawler->selectButton('Speichern')->form();
        $form['post[text]'] = $text;

        $limiterKey = (string) $this->getUser('testuser@criticalmass.in')->getId();
        $limiter = static::getContainer()->get('limiter.comment_post')->create($limiterKey);

        try {
            while ($limiter->consume()->isAccepted()) {
            }

            $client->submit($form);

            $this->assertResponseRedirects();
            $this->assertSame(0, $this->countPosts($text));
        } finally {
            // Der Zaehler ueberdauert den Test und traefe sonst spaetere.
            static::getContainer()->get('limiter.comment_post')->create($limiterKey)->reset();
        }
    }

    public function testCancelledRideStillTakesPosts(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        // Eine eigene Tour mit Slug: Ueber das Datum waere sie nicht eindeutig.
        $ride = (new Ride())
            ->setCity($this->getFirstRideForCity('hamburg')?->getCity())
            ->setTitle('Abgesagte Tour')
            ->setSlug('abgesagte-tour-' . uniqid())
            ->setDateTime(new \DateTime('2012-03-30 17:00:00'))
            ->setEnabled(false);

        $em = static::getContainer()->get('doctrine')->getManager();
        $em->persist($ride);
        $em->flush();

        $client->request('GET', sprintf('/post/write/ride/%d', $ride->getId()));
        $this->assertResponseIsSuccessful();

        $client->request('GET', '/hamburg/' . $ride->getSlug());
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('#comments');
        $this->assertSelectorExists('#form-post');

        $text = 'Rueckfrage zur Absage ' . uniqid('', true);
        $client->submit($client->getCrawler()->filter('#form-post')->form(['post[text]' => $text]));
        $this->assertResponseRedirects();
        $this->assertSame(1, $this->countPosts($text));
    }

    private function createThread(): Thread
    {
        $em = static::getContainer()->get('doctrine')->getManager();

        $thread = (new Thread())
            ->setTitle('Thema mit leerer Antwort')
            ->setSlug('thema-mit-leerer-antwort-' . uniqid())
            ->setBoard($em->getRepository(Board::class)->findOneBy(['enabled' => true]));
        $post = (new Post())
            ->setUser($this->getUser('testuser@criticalmass.in'))
            ->setThread($thread)
            ->setText('Erster Beitrag');
        $em->persist($thread);
        $em->persist($post);
        $thread->setFirstPost($post)->setLastPost($post);
        $em->flush();
        $this->createdThreadId = $thread->getId();

        return $thread;
    }

    /** @return iterable<string, array{class-string<Ride|Photo|Thread>, string}> */
    public static function postables(): iterable
    {
        yield 'ride' => [Ride::class, '/post/write/ride/%s'];
        yield 'photo' => [Photo::class, '/post/write/photo/%s'];
        yield 'thread' => [Thread::class, '/post/write/thread/%s'];
    }

    /** @param class-string<Ride|Photo|Thread> $class */
    #[DataProvider('postables')]
    public function testFailurePageLeadsBackToWhatWasCommented(string $class, string $path): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $postable = static::getContainer()->get('doctrine')->getRepository($class)->findOneBy(['enabled' => true], ['id' => 'ASC']);

        // Themen haben keine Fixtures.
        if (null === $postable && Thread::class === $class) {
            $postable = $this->createThread();
        }

        $this->assertNotNull($postable);
        $target = static::getContainer()->get(ObjectRouterInterface::class)->generate($postable);

        $crawler = $client->request('GET', sprintf($path, $postable instanceof Thread ? $postable->getSlug() : $postable->getId()));
        $form = $crawler->selectButton('Speichern')->form();
        $form['post[text]'] = '';
        $crawler = $client->submit($form);

        $this->assertResponseIsSuccessful();
        $cancel = $crawler->filter('#form-post')->selectLink('Abbrechen');
        $this->assertCount(1, $cancel);
        $this->assertSame($target, $cancel->attr('href'));

        $client->click($cancel->link());
        $this->assertResponseIsSuccessful();
    }
}
