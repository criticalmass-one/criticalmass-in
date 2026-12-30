<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Entity\Board;
use App\Entity\Post;
use App\Entity\PostReport;
use App\Entity\Ride;
use App\Entity\Thread;
use App\Enum\PostReportReasonEnum;
use App\Enum\PostReportStatusEnum;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Mime\Email;

/**
 * Entscheidungen ueber gemeldete Beitraege.
 */
class ModerationControllerTest extends AbstractControllerTestCase
{
    private const string AUTHOR = 'testuser@criticalmass.in';
    private const string REPORTER = 'cyclist@criticalmass.in';
    private const string ADMIN = 'admin@criticalmass.in';

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }

    private function createReportedPost(?Thread $thread = null): Post
    {
        $em = $this->em();

        $post = (new Post())
            ->setUser($this->getUser(self::AUTHOR))
            ->setText('Fragwuerdiger Beitrag ' . uniqid());

        if (null !== $thread) {
            $post->setThread($thread);
        } else {
            $post->setRide($em->getRepository(Ride::class)->findOneBy([]));
        }

        $report = (new PostReport($post))
            ->setReporter($this->getUser(self::REPORTER))
            ->setReason(PostReportReasonEnum::HARASSMENT);

        $em->persist($post);
        $em->persist($report);
        $em->flush();

        return $post;
    }

    /**
     * Die Felder des Formulars, so wie sie in der Liste stehen. Neue Meldungen stehen
     * hinten, andere Tests lassen offene zurueck.
     *
     * @return array<string, string>
     */
    private function fields(KernelBrowser $client, Post $post, string $action): array
    {
        for ($page = 1; $page <= 50; ++$page) {
            $form = $client->request('GET', '/moderation/reports?page=' . $page)
                ->filter(sprintf('form[action="/moderation/post/%d/%s"]', $post->getId(), $action));

            if (0 < $form->count()) {
                return $form->form()->getPhpValues();
            }
        }

        self::fail('Der Beitrag fehlt in der Liste.');
    }

    private function reload(Post $post): Post
    {
        $this->em()->clear();

        return $this->em()->getRepository(Post::class)->find($post->getId());
    }

    /**
     * @return list<PostReport>
     */
    private function reportsFor(Post $post): array
    {
        return $this->em()->getRepository(PostReport::class)->findBy(['post' => $post->getId()]);
    }

    public function testOnlyAdminsSeeTheReports(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::REPORTER);

        $client->request('GET', '/moderation/reports');

        self::assertResponseStatusCodeSame(403);
    }

    public function testAdminsSeeOpenReports(): void
    {
        $client = static::createClient();
        $post = $this->createReportedPost();
        $this->loginAs($client, self::ADMIN);

        $this->fields($client, $post, 'dismiss');
        $crawler = $client->getCrawler();

        self::assertResponseIsSuccessful();
        self::assertStringContainsString((string) $post->getText(), $crawler->filter(sprintf('#report-post-%d', $post->getId()))->text());
        self::assertStringContainsString('Beleidigung oder Belästigung', $crawler->filter(sprintf('#report-post-%d', $post->getId()))->text());
    }

    public function testRemovingNeedsAReason(): void
    {
        $client = static::createClient();
        $post = $this->createReportedPost();
        $this->loginAs($client, self::ADMIN);

        $client->request('POST', sprintf('/moderation/post/%d/remove', $post->getId()), [
            ...$this->fields($client, $post, 'remove'),
            'reason' => '   ',
        ]);

        self::assertResponseRedirects('/moderation/reports');
        self::assertTrue($this->reload($post)->getEnabled());
        self::assertTrue($this->reportsFor($post)[0]->isOpen());
    }

    public function testRemovingHidesThePostAndInformsEveryone(): void
    {
        $client = static::createClient();
        $post = $this->createReportedPost();
        $this->loginAs($client, self::ADMIN);

        $client->request('POST', sprintf('/moderation/post/%d/remove', $post->getId()), [
            ...$this->fields($client, $post, 'remove'),
            'reason' => 'Persönliche Beleidigung eines anderen Teilnehmers.',
        ]);

        self::assertResponseRedirects('/moderation/reports');
        self::assertFalse($this->reload($post)->getEnabled());

        $report = $this->reportsFor($post)[0];
        self::assertSame(PostReportStatusEnum::REMOVED, $report->getStatus());
        self::assertSame('Persönliche Beleidigung eines anderen Teilnehmers.', $report->getDecisionNote());
        self::assertSame(self::ADMIN, $report->getDecidedBy()?->getEmail());

        // Die Entscheidung an den Meldenden, die Begruendung an den Autor.
        self::assertEmailCount(2);
        $mails = [];
        foreach ($this->getMailerMessages() as $mail) {
            self::assertInstanceOf(Email::class, $mail);
            $mails[$mail->getTo()[0]->getAddress()] = $mail;
        }
        self::assertArrayHasKey(self::REPORTER, $mails);
        self::assertArrayHasKey(self::AUTHOR, $mails);
        self::assertStringContainsString('Persönliche Beleidigung eines anderen Teilnehmers.', (string) $mails[self::AUTHOR]->getHtmlBody());
    }

    public function testDismissingLeavesThePost(): void
    {
        $client = static::createClient();
        $post = $this->createReportedPost();
        $this->loginAs($client, self::ADMIN);

        $client->request('POST', sprintf('/moderation/post/%d/dismiss', $post->getId()), [
            ...$this->fields($client, $post, 'dismiss'),
        ]);

        self::assertResponseRedirects('/moderation/reports');
        self::assertTrue($this->reload($post)->getEnabled());
        self::assertSame(PostReportStatusEnum::DISMISSED, $this->reportsFor($post)[0]->getStatus());

        // Nur der Meldende erfaehrt davon, der Autor nicht.
        self::assertEmailCount(1);
        $mail = $this->getMailerMessages()[0];
        self::assertInstanceOf(Email::class, $mail);
        self::assertSame(self::REPORTER, $mail->getTo()[0]->getAddress());

        // Art. 16 Abs. 5 DSA: Die Entscheidung benennt den Beitrag.
        $html = (string) $mail->getHtmlBody();
        self::assertStringContainsString(sprintf('Beitrag Nr. %d', $post->getId()), $html);
        self::assertStringContainsString('Beleidigung oder Belästigung', $html);
        self::assertStringContainsString(sprintf('#post-%d', $post->getId()), $html, 'Mit Konto: Link zum stehengebliebenen Beitrag.');
    }

    public function testWithoutTokenNothingHappens(): void
    {
        $client = static::createClient();
        $post = $this->createReportedPost();
        $this->loginAs($client, self::ADMIN);

        $client->request('POST', sprintf('/moderation/post/%d/remove', $post->getId()), ['reason' => 'egal']);

        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->reload($post)->getEnabled());
    }

    public function testRemovingAThreadOpenerRemovesTheThread(): void
    {
        $client = static::createClient();
        $em = $this->em();

        $thread = (new Thread())
            ->setTitle('Gemeldetes Thema')
            ->setSlug('gemeldetes-thema-' . uniqid())
            ->setBoard($em->getRepository(Board::class)->findOneBy([]));
        $em->persist($thread);

        $post = $this->createReportedPost($thread);
        $thread->setFirstPost($post)->setLastPost($post);
        $em->flush();

        $this->loginAs($client, self::ADMIN);

        $client->request('POST', sprintf('/moderation/post/%d/remove', $post->getId()), [
            ...$this->fields($client, $post, 'remove'),
            'reason' => 'Spam.',
        ]);

        $em->clear();
        self::assertFalse($em->getRepository(Thread::class)->find($thread->getId())->getEnabled());
    }

    #[TestWith(['remove'])]
    #[TestWith(['dismiss'])]
    public function testOnlyTheReviewedVersionIsDecided(string $action): void
    {
        $client = static::createClient();
        $post = $this->createReportedPost();
        $this->loginAs($client, self::ADMIN);
        $fields = ['reason' => 'Grund'] + $this->fields($client, $post, $action);

        $this->reload($post)->setText('Neue Fassung')->setUpdatedAt(new \DateTime('+1 minute'));
        $this->em()->flush();

        foreach ([$fields, array_diff_key($fields, ['version' => true])] as $values) {
            $client->request('POST', sprintf('/moderation/post/%d/%s', $post->getId(), $action), $values);
            self::assertResponseRedirects('/moderation/reports');
            self::assertTrue($this->reload($post)->getEnabled());
            self::assertTrue($this->reportsFor($post)[0]->isOpen());
        }

        foreach (['v1', 'v2'] as $design) {
            $client->getCookieJar()->set(new Cookie('cm_design', $design));
            $this->fields($client, $post, $action);
            self::assertStringContainsString('nach der Meldung bearbeitet am', $client->getCrawler()->filter('#report-post-' . $post->getId())->text());
        }

        $client->request('POST', sprintf('/moderation/post/%d/%s', $post->getId(), $action), ['reason' => 'Grund'] + $this->fields($client, $post, $action));
        self::assertFalse($this->reportsFor($post)[0]->isOpen());
    }

    public function testDismissingLeavesNewerReportsOpen(): void
    {
        $client = static::createClient();
        $post = $this->createReportedPost();
        $this->loginAs($client, self::ADMIN);
        $fields = $this->fields($client, $post, 'dismiss');

        $em = $this->em();
        $em->persist((new PostReport($this->reload($post)))->setReason(PostReportReasonEnum::OTHER));
        $em->flush();

        $client->request('POST', sprintf('/moderation/post/%d/dismiss', $post->getId()), $fields);

        $em = $this->em();
        $em->clear();
        $reports = $em->getRepository(PostReport::class)->findBy(['post' => $post->getId()], ['id' => 'ASC']);
        self::assertSame([false, true], array_map(static fn (PostReport $report): bool => $report->isOpen(), $reports));
    }

    public function testTheListIsPaginated(): void
    {
        $client = static::createClient();
        $post = $this->createReportedPost();

        for ($i = 0; $i < 20; ++$i) {
            $this->createReportedPost();
            $this->em()->persist((new PostReport($post))->setReason(PostReportReasonEnum::OTHER));
        }

        $this->em()->flush();
        $this->loginAs($client, self::ADMIN);

        foreach (['v1', 'v2'] as $design) {
            $client->getCookieJar()->set(new Cookie('cm_design', $design));
            $crawler = $client->request('GET', '/moderation/reports');
            self::assertResponseIsSuccessful();
            self::assertCount(20, $crawler->filter('[id^="report-post-"]'));
            self::assertGreaterThan(0, $crawler->filter('a[href*="page=2"]')->count());

            $this->fields($client, $post, 'dismiss');
            $card = $client->getCrawler()->filter('#report-post-' . $post->getId())->text();
            self::assertStringContainsString('21 Meldungen', $card);
            self::assertStringContainsString('und 1 weitere', $card);
        }
    }

    private function addGuestReport(Post $post, string $email, PostReportReasonEnum $reason): void
    {
        $this->em()->persist((new PostReport($post))->setReporterEmail($email)->setReason($reason));
        $this->em()->flush();
    }

    /**
     * @return list<string> Empfaenger der Mails dieser Entscheidung
     */
    private function dismiss(KernelBrowser $client, Post $post): array
    {
        $client->request('POST', sprintf('/moderation/post/%d/dismiss', $post->getId()), $this->fields($client, $post, 'dismiss'));
        self::assertResponseRedirects('/moderation/reports');

        return array_values(array_map(static fn (Email $mail): string => $mail->getTo()[0]->getAddress(), array_filter(
            $this->getMailerMessages(),
            static fn ($mail): bool => $mail instanceof Email,
        )));
    }

    public function testAGuestMailboxHearsOfADecisionOnce(): void
    {
        $client = static::createClient();
        $post = $this->createReportedPost();
        $guest = 'gast.' . uniqid() . '@example.org';
        $other = 'anders.' . uniqid() . '@example.org';
        $this->addGuestReport($post, $guest, PostReportReasonEnum::SPAM);
        $this->addGuestReport($post, str_replace('@', '+zusatz@', $guest), PostReportReasonEnum::HARASSMENT);
        $this->addGuestReport($post, $other, PostReportReasonEnum::SPAM);
        $this->loginAs($client, self::ADMIN);

        $recipients = $this->dismiss($client, $post);

        self::assertCount(3, $recipients);
        self::assertContains(self::REPORTER, $recipients);
        self::assertContains($other, $recipients);

        foreach ($this->reportsFor($post) as $report) {
            self::assertFalse($this->em()->getRepository(PostReport::class)->find($report->getId())->isOpen());
        }
    }

    public function testDecisionMailsToAGuestMailboxAreLimitedPerDay(): void
    {
        $client = static::createClient();
        $post = $this->createReportedPost();
        $guest = 'gast.' . uniqid() . '@example.org';
        $this->addGuestReport($post, $guest, PostReportReasonEnum::SPAM);
        self::assertTrue(static::getContainer()->get('limiter.report_decision')->create($guest)->consume(20)->isAccepted());
        $this->loginAs($client, self::ADMIN);

        self::assertSame([self::REPORTER], $this->dismiss($client, $post));
    }
}
