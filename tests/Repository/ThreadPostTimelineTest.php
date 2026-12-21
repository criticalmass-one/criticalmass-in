<?php declare(strict_types=1);

namespace Tests\Repository;

use App\Entity\Post;
use App\Repository\PostRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * F14: Die Timeline der Startseite zeigte Antworten zurueckgezogener Themen
 * weiter an (Auszug, Verfasser, Link), weil der Collector nur p.enabled pruefte.
 */
class ThreadPostTimelineTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = static::getContainer()->get('doctrine')->getManager();
    }

    /**
     * @return list<int>
     */
    private function collectedIds(): array
    {
        $this->entityManager->clear();

        /** @var PostRepository $repository */
        $repository = $this->entityManager->getRepository(Post::class);

        return array_map(static fn (Post $post): int => (int) $post->getId(), $repository->findForTimelineThreadPostCollector());
    }

    public function testRepliesOfWithdrawnThreadAreNotCollected(): void
    {
        $reply = $this->entityManager->createQueryBuilder()
            ->select('p')
            ->from(Post::class, 'p')
            ->join('p.thread', 't')
            ->where('p.enabled = true')
            ->andWhere('t.enabled = true')
            ->andWhere('p <> t.firstPost')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        if (!$reply instanceof Post) {
            self::markTestSkipped('Keine Antwort in einem Thema in den Fixtures.');
        }

        $replyId = (int) $reply->getId();
        $threadId = (int) $reply->getThread()->getId();

        self::assertContains($replyId, $this->collectedIds());

        $connection = $this->entityManager->getConnection();
        $connection->executeStatement('UPDATE thread SET enabled = false WHERE id = ?', [$threadId]);

        try {
            self::assertNotContains($replyId, $this->collectedIds());
        } finally {
            $connection->executeStatement('UPDATE thread SET enabled = true WHERE id = ?', [$threadId]);
        }
    }
}
