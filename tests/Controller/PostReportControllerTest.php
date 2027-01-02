<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Criticalmass\Captcha\CaptchaInterface;
use App\Criticalmass\Mail\EmailNormalizer;
use App\Criticalmass\Router\PostUrlGenerator;
use App\Entity\Board;
use App\Entity\City;
use App\Entity\Photo;
use App\Entity\Post;
use App\Entity\PostReport;
use App\Entity\Ride;
use App\Entity\Thread;
use App\Entity\User;
use App\Enum\PostReportReasonEnum;
use App\Enum\PostReportStatusEnum;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Mime\Email;

/**
 * Beitraege melden — mit Konto und als Gast.
 */
class PostReportControllerTest extends AbstractControllerTestCase
{
    private const string AUTHOR = 'testuser@criticalmass.in';
    private const string REPORTER = 'cyclist@criticalmass.in';

    /**
     * Ein frischer Kommentar zu einer Hamburger Tour, damit kein Test die
     * Meldungen eines anderen sieht.
     */
    private function createPost(): Post
    {
        $em = static::getContainer()->get('doctrine')->getManager();

        $ride = $em->getRepository(Ride::class)
            ->createQueryBuilder('r')
            ->join('r.city', 'c')
            ->join('c.mainSlug', 'cs')
            ->where('cs.slug = :slug')
            ->setParameter('slug', 'hamburg')
            ->setMaxResults(1)
            ->getQuery()
            ->getSingleResult();

        $post = (new Post())
            ->setRide($ride)
            ->setUser($this->getUser(self::AUTHOR))
            ->setText('Gemeldeter Testbeitrag ' . uniqid());

        $em->persist($post);
        $em->flush();

        return $post;
    }

    private function resetLimiter(string $key): void
    {
        static::getContainer()->get('limiter.post_report')->create($key)->reset();

        foreach (['post_report_mail', 'post_report_mail_summary', 'report_receipt_global'] as $name) {
            static::getContainer()->get('limiter.'.$name)->create('all')->reset();
        }

        // Bei Gaesten zaehlt vor dem Captcha ein zweiter Begrenzer, ohne Praefix.
        if (str_starts_with($key, 'ip-')) {
            static::getContainer()->get('limiter.post_report_attempt')->create(substr($key, 3))->reset();
        }
    }

    /**
     * Ersetzt das Captcha, das sonst den Captcha-Server fragen wuerde.
     * Ohne disableReboot() baute der naechste Request den Container neu.
     *
     * @return CaptchaInterface&object{checks: int}
     */
    private function stubCaptcha(KernelBrowser $client, bool $solved): CaptchaInterface
    {
        $client->disableReboot();

        $captcha = new class($solved) implements CaptchaInterface {
            public int $checks = 0;

            public function __construct(private readonly bool $solved)
            {
            }

            public function checkCaptcha(Request $request): bool
            {
                ++$this->checks;

                return $this->solved;
            }
        };

        static::getContainer()->set(CaptchaInterface::class, $captcha);

        return $captcha;
    }

    /**
     * @return list<PostReport>
     */
    private function reportsFor(Post $post): array
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $em->clear();

        return $em->getRepository(PostReport::class)->findBy(['post' => $post->getId()]);
    }

    private function submitReport(KernelBrowser $client, Post $post, string $reason, string $explanation = '', ?string $email = null): void
    {
        $crawler = $client->request('GET', sprintf('/post/%d/report', $post->getId()));
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('#form-post-report')->form();
        $form['post_report[reason]'] = $reason;
        $form['post_report[explanation]'] = $explanation;
        /** @var ChoiceFormField $goodFaith */
        $goodFaith = $form['post_report[goodFaith]'];
        $goodFaith->tick();

        if (null !== $email) {
            $form['post_report[reporterEmail]'] = $email;
        }

        $client->submit($form);
    }

    public function testTheReportLinkShowsForOthersButNotForTheAuthor(): void
    {
        $client = static::createClient();
        $post = $this->createPost();
        $reportUrl = sprintf('/post/%d/report', $post->getId());
        $pageUrl = strtok(static::getContainer()->get(PostUrlGenerator::class)->generate($post), '#');

        $crawler = $client->request('GET', $pageUrl);
        self::assertCount(1, $crawler->filter(sprintf('a[href="%s"]', $reportUrl)), 'Gaeste koennen melden');

        $this->loginAs($client, self::REPORTER);
        $crawler = $client->request('GET', $pageUrl);
        self::assertCount(1, $crawler->filter(sprintf('a[href="%s"]', $reportUrl)));

        $this->loginAs($client, self::AUTHOR);
        $crawler = $client->request('GET', $pageUrl);
        self::assertCount(0, $crawler->filter(sprintf('a[href="%s"]', $reportUrl)));
    }

    public function testAUserReportsAPost(): void
    {
        $client = static::createClient();
        $post = $this->createPost();
        $reporter = $this->getUser(self::REPORTER);
        $this->resetLimiter('user-' . $reporter->getId());
        $this->loginAs($client, self::REPORTER);

        $this->submitReport($client, $post, 'SPAM');

        self::assertResponseRedirects();
        self::assertStringContainsString(sprintf('#post-%d', $post->getId()), (string) $client->getResponse()->headers->get('Location'));

        // Eine Mail an den Admin der Fixtures, eine Eingangsbestaetigung an den Meldenden.
        self::assertEmailCount(2);
        $recipients = [];
        foreach ($this->getMailerMessages() as $mail) {
            self::assertInstanceOf(Email::class, $mail);
            $recipients[] = $mail->getTo()[0]->getAddress();
        }
        self::assertContains('admin@criticalmass.in', $recipients);
        self::assertContains(self::REPORTER, $recipients);

        $reports = $this->reportsFor($post);
        self::assertCount(1, $reports);
        self::assertSame(PostReportReasonEnum::SPAM, $reports[0]->getReason());
        self::assertSame(PostReportStatusEnum::OPEN, $reports[0]->getStatus());
        self::assertSame($reporter->getId(), $reports[0]->getReporter()?->getId());
    }

    public function testIllegalContentNeedsAnExplanation(): void
    {
        $client = static::createClient();
        $post = $this->createPost();
        $this->loginAs($client, self::REPORTER);

        $this->submitReport($client, $post, 'ILLEGAL');

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Bitte erkläre kurz');
        self::assertCount(0, $this->reportsFor($post));
    }

    public function testTheGoodFaithStatementIsRequired(): void
    {
        $client = static::createClient();
        $post = $this->createPost();
        $this->loginAs($client, self::REPORTER);

        $crawler = $client->request('GET', sprintf('/post/%d/report', $post->getId()));
        $form = $crawler->filter('#form-post-report')->form();
        $form['post_report[reason]'] = 'SPAM';
        $client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertCount(0, $this->reportsFor($post));
    }

    public function testAuthorsCannotReportTheirOwnPost(): void
    {
        $client = static::createClient();
        $post = $this->createPost();
        $this->loginAs($client, self::AUTHOR);

        $client->request('GET', sprintf('/post/%d/report', $post->getId()));

        self::assertResponseRedirects();
        self::assertCount(0, $this->reportsFor($post));
    }

    public function testASecondReportBySamePersonIsNotStored(): void
    {
        $client = static::createClient();
        $post = $this->createPost();
        $this->resetLimiter('user-' . $this->getUser(self::REPORTER)->getId());
        $this->loginAs($client, self::REPORTER);

        $this->submitReport($client, $post, 'SPAM');
        $client->request('GET', sprintf('/post/%d/report', $post->getId()));

        self::assertResponseRedirects();
        self::assertCount(1, $this->reportsFor($post));
    }

    public function testWithdrawnPostsCannotBeReported(): void
    {
        $client = static::createClient();
        $post = $this->createPost();
        $post->setEnabled(false);
        static::getContainer()->get('doctrine')->getManager()->flush();

        $client->request('GET', sprintf('/post/%d/report', $post->getId()));

        self::assertResponseStatusCodeSame(404);
    }

    public function testPostsOfAWithdrawnThreadHaveNoReportPage(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get('doctrine')->getManager();

        $title = 'Zurueckgezogenes Thema ' . uniqid();
        $thread = (new Thread())
            ->setTitle($title)
            ->setSlug('zurueckgezogenes-thema-' . uniqid())
            ->setBoard($em->getRepository(Board::class)->findOneBy([]))
            ->setEnabled(false);
        $post = (new Post())
            ->setThread($thread)
            ->setUser($this->getUser(self::AUTHOR))
            ->setText('Beitrag in ' . $title);

        $em->persist($thread);
        $em->persist($post);
        $em->flush();

        $client->request('GET', sprintf('/post/%d/report', $post->getId()));

        self::assertResponseStatusCodeSame(404);
    }

    public function testCommentsOnAHiddenPhotoHaveNoReportPage(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get('doctrine')->getManager();

        $photo = (new Photo())
            ->setUser($this->getUser(self::AUTHOR))
            ->setCity($em->getRepository(City::class)->findOneBy([]))
            ->setCreationDateTime(new \DateTime())
            ->setEnabled(false);
        $photo->setImageName('ausgeblendet.jpg');
        $post = (new Post())
            ->setPhoto($photo)
            ->setUser($this->getUser(self::AUTHOR))
            ->setText('Kommentar zum Foto ' . uniqid());

        $em->persist($photo);
        $em->persist($post);
        $em->flush();

        $client->request('GET', sprintf('/post/%d/report', $post->getId()));

        self::assertResponseStatusCodeSame(404);

        $em->remove($post);
        $em->remove($photo);
        $em->flush();
    }

    public function testCommentsOnAPhotoForMembersCanBeReportedByMembersOnly(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get('doctrine')->getManager();

        $city = $this->createPost()->getRide()?->getCity();
        self::assertInstanceOf(City::class, $city);
        $slug = 'tour-mit-fotos-fuer-angemeldete-' . uniqid();
        $ride = (new Ride())
            ->setCity($city)
            ->setTitle('Tour mit Fotos fuer Angemeldete')
            ->setSlug($slug)
            ->setDateTime(new \DateTime('2012-03-30 18:00:00'))
            ->setRestrictedPhotoAccess(true);
        $photo = (new Photo())
            ->setUser($this->getUser(self::AUTHOR))
            ->setCity($city)
            ->setRide($ride)
            ->setCreationDateTime(new \DateTime('2012-03-30 19:00:00'));
        $photo->setImageName('fuer-angemeldete.jpg');
        $post = (new Post())
            ->setPhoto($photo)
            ->setUser($this->getUser(self::AUTHOR))
            ->setText('Kommentar zum Foto ' . uniqid());

        $em->persist($ride);
        $em->persist($photo);
        $em->persist($post);
        $em->flush();

        $reportUrl = sprintf('/post/%d/report', $post->getId());

        $client->request('GET', $reportUrl);
        $guestStatus = $client->getResponse()->getStatusCode();

        $this->loginAs($client, self::REPORTER);
        $client->request('GET', $reportUrl);
        $memberStatus = $client->getResponse()->getStatusCode();

        // Aufraeumen vor den Pruefungen: Andere Tests zaehlen Touren und Fotos.
        $em = static::getContainer()->get('doctrine')->getManager();
        foreach ([[Post::class, $post->getId()], [Photo::class, $photo->getId()], [Ride::class, $ride->getId()]] as [$class, $id]) {
            $em->remove($em->find($class, $id));
            $em->flush();
        }

        self::assertSame(404, $guestStatus);
        self::assertSame(200, $memberStatus);
    }

    public function testGuestsReportWithAnAddressAndACaptcha(): void
    {
        $client = static::createClient();
        $this->stubCaptcha($client, true);
        $this->resetLimiter('ip-127.0.0.1');
        $post = $this->createPost();

        $this->submitReport($client, $post, 'HARASSMENT', '', 'gast@example.org');

        self::assertResponseRedirects();

        $reports = $this->reportsFor($post);
        self::assertCount(1, $reports);
        self::assertNull($reports[0]->getReporter());
        self::assertSame('gast@example.org', $reports[0]->getContactEmail());
    }

    public function testGuestsWithoutASolvedCaptchaAreTurnedAway(): void
    {
        $client = static::createClient();
        $this->stubCaptcha($client, false);
        $this->resetLimiter('ip-127.0.0.1');
        $post = $this->createPost();

        $this->submitReport($client, $post, 'SPAM', '', 'gast@example.org');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $this->reportsFor($post));
    }

    public function testGuestAttemptsAreLimitedBeforeTheCaptchaIsChecked(): void
    {
        $client = static::createClient();
        $captcha = $this->stubCaptcha($client, false);
        $client->setServerParameter('REMOTE_ADDR', '192.0.2.50');
        $this->resetLimiter('ip-192.0.2.50');
        $post = $this->createPost();

        for ($i = 1; $i <= 20; ++$i) {
            $this->submitReport($client, $post, 'SPAM', '', 'gast@example.org');
            self::assertResponseIsSuccessful();
        }

        $this->submitReport($client, $post, 'SPAM', 'Bleibt stehen', 'gast@example.org');

        self::assertResponseStatusCodeSame(429);
        self::assertSame(20, $captcha->checks);
        self::assertSelectorTextContains('#form-post-report textarea', 'Bleibt stehen');
        self::assertCount(0, $this->reportsFor($post));

        $this->resetLimiter('ip-192.0.2.50');
    }

    public function testGuestsMustLeaveAnAddress(): void
    {
        $client = static::createClient();
        $this->stubCaptcha($client, true);
        $post = $this->createPost();

        $this->submitReport($client, $post, 'SPAM', '', '');

        self::assertResponseStatusCodeSame(422);
        self::assertCount(0, $this->reportsFor($post));
    }

    public function testTheEleventhReportWithinAnHourIsRejected(): void
    {
        $client = static::createClient();
        $reporter = $this->getUser(self::REPORTER);
        $this->resetLimiter('user-' . $reporter->getId());
        $this->loginAs($client, self::REPORTER);

        for ($i = 1; $i <= 10; ++$i) {
            $post = $this->createPost();
            $this->submitReport($client, $post, 'SPAM');
            self::assertCount(1, $this->reportsFor($post), sprintf('Meldung %d sollte durchgehen', $i));
        }

        $post = $this->createPost();
        $this->submitReport($client, $post, 'SPAM');

        self::assertCount(0, $this->reportsFor($post));
    }

    private int $mailOffset = 0;

    /**
     * Ohne Reboot (stubCaptcha) haelt der Mail-Logger alle Mails des Tests;
     * gezaehlt wird nur, was seit dem letzten markMails() dazukam.
     */
    private function markMails(): void
    {
        $this->mailOffset = \count($this->getMailerMessages());
    }

    /**
     * @return list<Email>
     */
    private function mailsTo(string $address): array
    {
        return array_values(array_filter(
            array_slice($this->getMailerMessages(), $this->mailOffset),
            static fn ($mail): bool => $mail instanceof Email && $address === $mail->getTo()[0]->getAddress()
        ));
    }

    private function resetReceiptLimiter(string $email): void
    {
        static::getContainer()->get('limiter.report_receipt')->create(EmailNormalizer::limiterKey($email))->reset();
    }

    /**
     * F19: Die Bestaetigung an eine unbestaetigte Adresse zitiert den Beitrag
     * nicht. Sonst liesse sich ein selbst geschriebener Text unter unserem Namen
     * an beliebige Adressen schicken.
     */
    public function testTheReceiptDoesNotQuoteThePost(): void
    {
        $client = static::createClient();
        $this->stubCaptcha($client, true);
        $this->resetLimiter('ip-127.0.0.1');
        $guest = 'opfer.' . uniqid() . '@example.org';
        $this->resetReceiptLimiter($guest);
        $post = $this->createPost();

        $this->markMails();
        $this->submitReport($client, $post, 'SPAM', '', $guest);

        $receipts = $this->mailsTo($guest);
        self::assertCount(1, $receipts);
        self::assertStringNotContainsString((string) $post->getText(), (string) $receipts[0]->getHtmlBody());
        self::assertSame('Deine Meldung ist bei uns eingegangen', $receipts[0]->getSubject());
        self::assertStringContainsString('Danke für deine Meldung', (string) $receipts[0]->getHtmlBody());
    }

    public function testAGuestAddressGetsOnlyAFewReceiptsPerDay(): void
    {
        $client = static::createClient();
        $this->stubCaptcha($client, true);
        $guest = 'viel.' . uniqid() . '@example.org';
        $this->resetReceiptLimiter($guest);

        for ($i = 1; $i <= 4; ++$i) {
            // Wechselnde IPs, damit nur die Grenze je Adresse greift.
            $client->setServerParameter('REMOTE_ADDR', '192.0.2.' . $i);
            $this->resetLimiter('ip-192.0.2.' . $i);
            $post = $this->createPost();

            $this->markMails();
            $this->submitReport($client, $post, 'SPAM', '', 3 === $i ? strtoupper($guest) : $guest);

            self::assertCount(1, $this->reportsFor($post), 'Die Meldung selbst geht immer ein.');
            self::assertCount($i <= 3 ? 1 : 0, $this->mailsTo(3 === $i ? strtoupper($guest) : $guest), sprintf('Meldung %d', $i));
        }
    }

    /**
     * Liest und leert die Meldungen, die die naechste Seite zeigen wuerde.
     *
     * @return array<string, array<mixed>>
     */
    private function flashes(KernelBrowser $client): array
    {
        $session = $client->getRequest()->getSession();
        self::assertInstanceOf(FlashBagAwareSessionInterface::class, $session);

        $flashes = $session->getFlashBag()->all();
        $session->save();

        return $flashes;
    }

    public function testAGuestCannotReportTheSamePostTwiceWithTheSameAddress(): void
    {
        $client = static::createClient();
        $this->stubCaptcha($client, true);
        $this->resetLimiter('ip-127.0.0.1');
        $guest = 'doppelt.' . uniqid() . '@example.org';
        $this->resetReceiptLimiter($guest);
        $post = $this->createPost();

        $this->submitReport($client, $post, 'SPAM', '', $guest);
        $firstLocation = $client->getResponse()->headers->get('Location');
        $firstFlashes = $this->flashes($client);
        $this->markMails();
        $this->submitReport($client, $post, 'SPAM', '', ' ' . strtoupper($guest));

        // Die Antwort ist dieselbe wie bei der ersten Meldung.
        self::assertResponseRedirects($firstLocation);
        self::assertNotSame([], $firstFlashes);
        self::assertSame($firstFlashes, $this->flashes($client));

        self::assertCount(1, $this->reportsFor($post));
        self::assertSame([], $this->mailsTo(strtoupper($guest)));
    }

    public function testAGuestAddressCanReportTheSamePostForAnotherReason(): void
    {
        $client = static::createClient();
        $this->stubCaptcha($client, true);
        $this->resetLimiter('ip-127.0.0.1');
        $guest = 'grund.' . uniqid() . '@example.org';
        $this->resetReceiptLimiter($guest);
        $post = $this->createPost();

        $this->submitReport($client, $post, 'SPAM', '', $guest);
        $this->markMails();
        $this->submitReport($client, $post, 'ILLEGAL', 'Neue Erklärung', $guest);

        self::assertResponseRedirects();
        self::assertCount(2, $this->reportsFor($post));
        self::assertCount(1, $this->mailsTo('admin@criticalmass.in'));
    }

    public function testAdminsHearOnlyOfTheFirstOpenReportOfAPostPerReason(): void
    {
        $client = static::createClient();
        $this->stubCaptcha($client, true);
        $this->resetLimiter('ip-127.0.0.1');
        $post = $this->createPost();

        $this->markMails();
        $this->submitReport($client, $post, 'SPAM', '', 'erste.' . uniqid() . '@example.org');
        self::assertCount(1, $this->mailsTo('admin@criticalmass.in'));

        $this->markMails();
        $this->submitReport($client, $post, 'SPAM', '', 'zweite.' . uniqid() . '@example.org');
        self::assertCount(2, $this->reportsFor($post));
        self::assertSame([], $this->mailsTo('admin@criticalmass.in'));

        // Ein schwerwiegenderer Grund geht nicht in der offenen Spam-Meldung unter.
        $this->markMails();
        $this->submitReport($client, $post, 'PRIVACY', '', 'dritte.' . uniqid() . '@example.org');
        self::assertCount(3, $this->reportsFor($post));
        self::assertCount(1, $this->mailsTo('admin@criticalmass.in'));
    }

    public function testAdminsGetOneSummaryWhenTooManyReportsComeIn(): void
    {
        $client = static::createClient();
        $this->stubCaptcha($client, true);
        $this->resetLimiter('ip-127.0.0.1');
        static::getContainer()->get('limiter.post_report_mail')->create('all')->consume(30);

        $this->markMails();
        $first = $this->createPost();
        $this->submitReport($client, $first, 'SPAM', '', 'erste.' . uniqid() . '@example.org');
        $second = $this->createPost();
        $this->submitReport($client, $second, 'SPAM', '', 'zweite.' . uniqid() . '@example.org');

        $mails = $this->mailsTo('admin@criticalmass.in');
        self::assertCount(1, $mails);
        self::assertSame('Weitere Meldungen in der Moderation', $mails[0]->getSubject());
        self::assertCount(1, $this->reportsFor($first));
        self::assertCount(1, $this->reportsFor($second));

        $this->resetLimiter('ip-127.0.0.1');
    }

    public function testTheCapAcrossAllGuestReceiptsKeepsReportsAndAccounts(): void
    {
        $client = static::createClient();
        $this->stubCaptcha($client, true);
        $this->resetLimiter('ip-127.0.0.1');
        $this->resetLimiter('user-' . $this->getUser(self::REPORTER)->getId());
        static::getContainer()->get('limiter.report_receipt_global')->create('all')->consume(200);
        $guest = 'gesamt.' . uniqid() . '@example.org';
        $post = $this->createPost();

        $this->markMails();
        $this->submitReport($client, $post, 'SPAM', '', $guest);
        self::assertResponseRedirects();
        self::assertCount(1, $this->reportsFor($post));
        self::assertSame([], $this->mailsTo($guest));

        $this->loginAs($client, self::REPORTER);
        $this->submitReport($client, $this->createPost(), 'SPAM');
        self::assertCount(1, $this->mailsTo(self::REPORTER));

        $this->resetLimiter('ip-127.0.0.1');
    }

    public function testTheGuestReceiptNamesThePostByNumberAndReason(): void
    {
        $client = static::createClient();
        $this->stubCaptcha($client, true);
        $this->resetLimiter('ip-127.0.0.1');
        $guest = 'nummer.' . uniqid() . '@example.org';
        $this->resetReceiptLimiter($guest);
        $post = $this->createPost();

        $this->markMails();
        $this->submitReport($client, $post, 'SPAM', '', $guest);

        $receipts = $this->mailsTo($guest);
        self::assertCount(1, $receipts);
        $html = (string) $receipts[0]->getHtmlBody();
        self::assertStringContainsString(sprintf('Beitrag Nr. %d', $post->getId()), $html);
        self::assertStringContainsString('Spam', $html);
        self::assertStringNotContainsString('#post-', $html, 'Gaeste bekommen keinen Link.');
    }

    public function testAnAccountHolderGetsExcerptAndLinkInTheReceipt(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::REPORTER);
        $this->resetLimiter('user-' . $this->getUser(self::REPORTER)->getId());
        $post = $this->createPost();

        $this->markMails();
        $this->submitReport($client, $post, 'SPAM');

        $receipts = $this->mailsTo(self::REPORTER);
        self::assertCount(1, $receipts);
        $html = (string) $receipts[0]->getHtmlBody();
        self::assertStringContainsString((string) $post->getText(), $html);
        self::assertStringContainsString(sprintf('#post-%d', $post->getId()), $html);
    }

    public function testAGuestAddressWithADisplayNameIsRejected(): void
    {
        $client = static::createClient();
        $this->stubCaptcha($client, true);
        $this->resetLimiter('ip-127.0.0.1');
        $post = $this->createPost();

        $this->submitReport($client, $post, 'SPAM', '', 'kontakt@adfc.example <opfer@example.com>');

        self::assertResponseStatusCodeSame(422);
        self::assertCount(0, $this->reportsFor($post));
    }

    public function testSpellingsOfOneMailboxCountAsTheSameGuest(): void
    {
        $client = static::createClient();
        $this->stubCaptcha($client, true);
        $this->resetLimiter('ip-127.0.0.1');
        $guest = 'postfach.' . uniqid() . '@example.org';
        $this->resetReceiptLimiter($guest);
        $post = $this->createPost();

        $this->submitReport($client, $post, 'SPAM', '', $guest);
        $this->submitReport($client, $post, 'SPAM', '', str_replace('@', '+zusatz@', $guest));

        self::assertResponseRedirects();
        self::assertCount(1, $this->reportsFor($post));
    }
}
