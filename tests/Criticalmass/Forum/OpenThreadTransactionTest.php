<?php declare(strict_types=1);

namespace Tests\Criticalmass\Forum;

use App\Criticalmass\Forum\OpenThreadTransaction;
use App\Entity\Board;
use App\Entity\Post;
use App\Entity\Thread;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Das Thema ist hier wirklich gespeichert, denn eine zweite Verbindung greift darauf zu.
 */
final class OpenThreadTransactionTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Thread $thread;
    private int $threadId;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $post = (new Post())->setText('Anfang');
        $this->thread = (new Thread())
            ->setTitle('Sperre')
            ->setSlug('sperre-' . bin2hex(random_bytes(6)))
            ->setBoard($this->em->getRepository(Board::class)->findOneBy(['enabled' => true]))
            ->setFirstPost($post)
            ->setLastPost($post);
        $this->em->persist($this->thread);
        $this->em->persist($post);
        $this->em->flush();
        $post->setThread($this->thread);
        $this->em->flush();
        $this->threadId = (int) $this->thread->getId();
    }

    protected function tearDown(): void
    {
        $connection = $this->em->getConnection();
        $connection->executeStatement('UPDATE post SET thread_id = NULL WHERE thread_id = ?', [$this->threadId]);
        $postId = $connection->fetchOne('SELECT firstpost_id FROM thread WHERE id = ?', [$this->threadId]);
        $connection->executeStatement('DELETE FROM thread WHERE id = ?', [$this->threadId]);
        $connection->executeStatement('DELETE FROM post WHERE id = ?', [$postId]);
        parent::tearDown();
    }

    public function testTheThreadCannotBeWithdrawnWhileAReplyIsWritten(): void
    {
        $other = DriverManager::getConnection($this->em->getConnection()->getParams());
        $other->executeStatement("SET lock_timeout = '200ms'");
        $withdraw = fn (): int|string => $other->executeStatement('UPDATE thread SET enabled = false WHERE id = ?', [$this->threadId]);
        $blocked = false;

        try {
            $written = (new OpenThreadTransaction($this->em))->write($this->thread, function () use ($withdraw, &$blocked): void {
                try {
                    $withdraw();
                } catch (DriverException) {
                    $blocked = true;
                }

                $this->thread->incPostNumber();
            });

            self::assertTrue($written);
            self::assertTrue($blocked);
            self::assertSame(1, $withdraw(), 'Danach geht es.');
        } finally {
            $other->close();
        }
    }

    /** @return iterable<string, array{string}> */
    public static function changes(): iterable
    {
        yield 'withdrawn' => ['enabled = false'];
        yield 'locked' => ['locked = true'];
    }

    /** Das geladene Objekt weiss von der Aenderung noch nichts. */
    #[DataProvider('changes')]
    public function testAThreadClosedMeanwhileTakesNoReply(string $change): void
    {
        $this->em->getConnection()->executeStatement('UPDATE thread SET ' . $change . ' WHERE id = ?', [$this->threadId]);
        self::assertTrue($this->thread->isOpenForPosts());

        self::assertFalse((new OpenThreadTransaction($this->em))->write($this->thread, static fn () => self::fail('Es wird nichts geschrieben.')));
        self::assertTrue($this->em->isOpen());
    }
}
