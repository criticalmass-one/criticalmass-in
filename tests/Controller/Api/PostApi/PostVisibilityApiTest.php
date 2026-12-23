<?php declare(strict_types=1);

namespace Tests\Controller\Api\PostApi;

use App\Entity\City;
use App\Entity\Post;
use App\Entity\Thread;
use App\Mcp\Tool\GetPostTool;
use App\Mcp\Tool\McpToolException;
use Tests\Controller\Api\AbstractApiControllerTestCase;

/**
 * F14: Zurueckgezogene Beitraege und Beitraege zurueckgezogener Themen waren
 * ueber GET /api/post/{id}, MCP get_post und die Liste /api/post weiter lesbar.
 * Jede Testmethode laeuft in einer zurueckgerollten Transaktion.
 */
class PostVisibilityApiTest extends AbstractApiControllerTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->client->disableReboot();
        $this->entityManager->getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $connection = $this->entityManager->getConnection();

        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        }

        parent::tearDown();
    }

    private function city(): City
    {
        $city = $this->entityManager->getRepository(City::class)
            ->createQueryBuilder('c')
            ->join('c.mainSlug', 'cs')
            ->where('cs.slug = :slug')
            ->setParameter('slug', 'hamburg')
            ->getQuery()
            ->getSingleResult();
        self::assertInstanceOf(City::class, $city);

        return $city;
    }

    /**
     * @return array{Thread, Post}
     */
    private function createThread(bool $threadEnabled, bool $postEnabled): array
    {
        $thread = new Thread();
        $post = new Post();

        $thread
            ->setCity($this->city())
            ->setTitle('F14 ' . bin2hex(random_bytes(4)))
            ->setSlug('f14-' . bin2hex(random_bytes(4)))
            ->setFirstPost($post)
            ->setLastPost($post)
            ->setEnabled($threadEnabled);

        $post
            ->setThread($thread)
            ->setText('Geheimer Text ' . bin2hex(random_bytes(4)))
            ->setDateTime(new \DateTime())
            ->setEnabled($postEnabled);

        $this->entityManager->persist($post);
        $this->entityManager->persist($thread);
        $this->entityManager->flush();

        return [$thread, $post];
    }

    /** @return list<int> */
    private function listedIds(): array
    {
        $this->client->request('GET', '/api/post', ['size' => 50, 'orderBy' => 'id', 'orderDirection' => 'desc']);
        self::assertResponseIsSuccessful();

        return array_map(static fn (array $post): int => (int) $post['id'], json_decode((string) $this->client->getResponse()->getContent(), true));
    }

    public function testVisiblePostIsReturned(): void
    {
        [, $post] = $this->createThread(true, true);

        $this->client->request('GET', '/api/post/' . $post->getId());
        self::assertResponseIsSuccessful();
        self::assertContains($post->getId(), $this->listedIds());
    }

    public function testWithdrawnPostIsNotReturnedById(): void
    {
        [, $post] = $this->createThread(true, false);

        $this->client->request('GET', '/api/post/' . $post->getId());
        self::assertResponseStatusCodeSame(404);
    }

    public function testPostOfWithdrawnThreadIsNotReturned(): void
    {
        [, $post] = $this->createThread(false, true);

        $this->client->request('GET', '/api/post/' . $post->getId());
        self::assertResponseStatusCodeSame(404);

        self::assertNotContains($post->getId(), $this->listedIds());
    }

    public function testMcpGetPostHidesWithdrawnPost(): void
    {
        [, $withdrawn] = $this->createThread(true, false);
        [, $inWithdrawnThread] = $this->createThread(false, true);
        [, $visible] = $this->createThread(true, true);

        /** @var GetPostTool $tool */
        $tool = static::getContainer()->get(GetPostTool::class);

        self::assertStringContainsString((string) $visible->getText(), $tool->call(['postId' => $visible->getId()]));

        foreach ([$withdrawn, $inWithdrawnThread] as $post) {
            try {
                $tool->call(['postId' => $post->getId()]);
                self::fail('get_post darf zurückgezogene Beiträge nicht ausliefern.');
            } catch (McpToolException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
