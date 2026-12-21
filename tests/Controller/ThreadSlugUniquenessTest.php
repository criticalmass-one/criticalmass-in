<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Entity\Board;
use App\Entity\Post;
use App\Entity\Thread;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * F20: Neue Themen bekamen den Slug ungeprueft aus dem Titel. Ein zweites Thema
 * gleichen Titels teilte sich die Adresse mit dem ersten, und welches davon
 * Aufrufe, Antworten und Moderation trafen, entschied die Datenbank.
 */
class ThreadSlugUniquenessTest extends AbstractControllerTestCase
{
    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }

    private function createThreadViaForm(KernelBrowser $client, string $title): void
    {
        $crawler = $client->request('GET', '/boards/general/addthread');
        $form = $crawler->selectButton('Speichern')->form();
        $form['form[title]'] = $title;
        $form['form[message]'] = 'Nachricht zu ' . $title;
        $client->submit($form);

        self::assertResponseRedirects();
    }

    public function testThreadsWithSameTitleGetDistinctSlugs(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $title = 'Gleicher Titel ' . bin2hex(random_bytes(4));

        $this->createThreadViaForm($client, $title);
        $this->createThreadViaForm($client, $title);

        $this->em()->clear();
        $threads = $this->em()->getRepository(Thread::class)->findBy(['title' => $title], ['id' => 'ASC']);

        self::assertCount(2, $threads);
        self::assertNotSame($threads[0]->getSlug(), $threads[1]->getSlug());
        self::assertSame($threads[0]->getSlug() . '-2', $threads[1]->getSlug());

        // Jede Adresse fuehrt zu ihrem eigenen Thema.
        foreach ($threads as $thread) {
            $crawler = $client->request('GET', sprintf('/boards/general/thread/%s', $thread->getSlug()));
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('Nachricht zu ' . $title, $crawler->text());
        }
    }

    public function testTitleWithoutLettersStillGetsAnAddress(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $marker = bin2hex(random_bytes(4));
        $crawler = $client->request('GET', '/boards/general/addthread');
        $form = $crawler->selectButton('Speichern')->form();
        $form['form[title]'] = '!!!';
        $form['form[message]'] = 'Satzzeichen ' . $marker;
        $client->submit($form);

        $this->em()->clear();
        $post = $this->em()->getRepository(Post::class)->findOneBy(['text' => 'Satzzeichen ' . $marker]);
        self::assertNotNull($post);
        self::assertNotSame('', $post->getThread()?->getSlug());
    }

    /**
     * Bestandsdubletten loest der Resolver immer auf das aelteste Thema auf, damit
     * Moderation und Aufrufe stets dasselbe Thema treffen.
     */
    public function testExistingDuplicateSlugResolvesToOldestThread(): void
    {
        $client = static::createClient();
        $em = $this->em();
        $board = $em->getRepository(Board::class)->findOneBy(['slug' => 'general']);
        self::assertNotNull($board);

        $slug = 'dublette-' . bin2hex(random_bytes(4));
        $ids = [];

        foreach (['Original', 'Kopie'] as $label) {
            $thread = new Thread();
            $post = (new Post())->setThread($thread)->setUser($this->getUser('testuser@criticalmass.in'))->setText($label . ' ' . $slug)->setDateTime(new \DateTime());
            $thread->setBoard($board)->setTitle($label . ' ' . $slug)->setSlug($slug)->setFirstPost($post)->setLastPost($post);
            $em->persist($post);
            $em->persist($thread);
            $em->flush();
            $ids[] = $thread->getId();
        }

        try {
            for ($i = 0; $i < 3; ++$i) {
                $crawler = $client->request('GET', sprintf('/boards/general/thread/%s', $slug));
                self::assertResponseIsSuccessful();
                self::assertStringContainsString('Original ' . $slug, $crawler->text());
                self::assertStringNotContainsString('Kopie ' . $slug, $crawler->text());
            }
        } finally {
            $em = $this->em();
            $em->clear();

            foreach ($ids as $id) {
                $thread = $em->find(Thread::class, $id);
                $firstPost = $thread->getFirstPost();
                $thread->setFirstPost(null)->setLastPost(null);
                $em->flush();
                $em->remove($firstPost);
                $em->remove($thread);
                $em->flush();
            }
        }
    }
}
