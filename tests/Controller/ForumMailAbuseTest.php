<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Entity\Board;
use App\Entity\City;
use App\Entity\CitySlug;
use App\Entity\Post;
use App\Entity\Thread;
use App\Notifier\ForumPostNotification;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\RateLimiter\LimiterInterface;

/**
 * Sicherheitspruefung F26 und G9: Forenbeitraege loesen Mails an Abonnenten aus.
 * Zurueckgezogene Themen nehmen keine Antworten mehr an, Themen und Antworten
 * sind gedrosselt, und die Mail traegt keinen frei gewaehlten Betreff.
 */
class ForumMailAbuseTest extends AbstractControllerTestCase
{
    private const AUTHOR = 'testuser@criticalmass.in';
    private const READER = 'cyclist@criticalmass.in';

    private function openThread(KernelBrowser $client, string $title, string $message = 'Erster Beitrag.'): ?Thread
    {
        $crawler = $client->request('GET', '/boards/general/addthread');

        $form = $crawler->selectButton('Speichern')->form();
        $form['form[title]'] = $title;
        $form['form[message]'] = $message;

        $client->submit($form);

        return static::getContainer()->get('doctrine')->getRepository(Thread::class)->findOneBy(['title' => $title]);
    }

    private function reply(KernelBrowser $client, string $threadSlug, string $message): void
    {
        $crawler = $client->request('GET', '/post/write/thread/' . $threadSlug);
        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('Speichern')->form();
        $form['post[text]'] = $message;

        $client->submit($form);
    }

    private function postCount(string $threadSlug): int
    {
        $doctrine = static::getContainer()->get('doctrine');
        $doctrine->getManager()->clear();

        return (int) $doctrine->getRepository(Post::class)->createQueryBuilder('p')
            ->select('COUNT(p.id)')
            ->join('p.thread', 't')
            ->where('t.slug = :slug')
            ->setParameter('slug', $threadSlug)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Mails an eine Adresse, deren Text eine Stelle des Beitrags enthaelt. Der
     * Mail-Logger haelt auch Mails frueherer Requests desselben Tests.
     *
     * @return list<TemplatedEmail>
     */
    private function mailsTo(string $address, string $needle): array
    {
        return array_values(array_filter(
            self::getMailerMessages(),
            static fn ($mail): bool => $mail instanceof TemplatedEmail
                && $address === $mail->getTo()[0]->getAddress()
                && str_contains((string) $mail->getTextBody(), $needle)
        ));
    }

    private function exhaust(LimiterInterface $limiter): void
    {
        while ($limiter->consume()->isAccepted()) {
        }
    }

    private function withdraw(string $threadSlug): void
    {
        $doctrine = static::getContainer()->get('doctrine');
        $doctrine->getManager()->clear();
        $thread = $doctrine->getRepository(Thread::class)->findOneBy(['slug' => $threadSlug]);
        $thread->setEnabled(false);
        $doctrine->getManager()->flush();
    }

    public function testAWithdrawnThreadTakesNoReplies(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::AUTHOR);
        $slug = (string) $this->openThread($client, 'Gleich zurueckgezogen ' . uniqid())?->getSlug();

        $this->loginAs($client, self::READER);
        $crawler = $client->request('GET', '/post/write/thread/' . $slug);
        $token = (string) $crawler->filter('input[name="post[_token]"]')->attr('value');

        $this->withdraw($slug);
        $before = $this->postCount($slug);

        $client->request('GET', '/post/write/thread/' . $slug);
        self::assertResponseStatusCodeSame(404);

        $client->request('POST', '/post/write/thread/' . $slug, ['post' => ['text' => 'Trotzdem geantwortet', '_token' => $token]]);
        self::assertResponseStatusCodeSame(404);

        self::assertSame($before, $this->postCount($slug));
        self::assertEmailCount(0);
    }

    public function testTheGenericWriteRouteIsGone(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::AUTHOR);
        $slug = (string) $this->openThread($client, 'Ohne Umweg ' . uniqid())?->getSlug();
        $this->withdraw($slug);
        $before = $this->postCount($slug);

        // Loeste das Thema per ?threadSlug= auf und ging an allen Pruefungen vorbei.
        $client->request('POST', '/post/write?threadSlug=' . $slug, ['post' => ['text' => 'Am Umweg vorbei']]);

        self::assertFalse($client->getResponse()->isSuccessful());
        self::assertSame($before, $this->postCount($slug));
    }

    public function testRepliesAreThrottled(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::AUTHOR);
        $slug = (string) $this->openThread($client, 'Viele Antworten ' . uniqid())?->getSlug();

        $this->loginAs($client, self::READER);
        $this->reply($client, $slug, 'Erste Antwort, die durchgeht.');
        self::assertResponseRedirects();
        $before = $this->postCount($slug);

        $this->exhaust(static::getContainer()->get('limiter.forum_post')->create((string) $this->getUser(self::READER)->getId()));
        $this->reply($client, $slug, 'Diese Antwort ist eine zu viel.');

        self::assertResponseRedirects();
        self::assertSame($before, $this->postCount($slug));
    }

    public function testNewThreadsAreThrottled(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::AUTHOR);

        $this->exhaust(static::getContainer()->get('limiter.forum_thread')->create((string) $this->getUser(self::AUTHOR)->getId()));
        $title = 'Ein Thema zu viel ' . uniqid();

        self::assertNull($this->openThread($client, $title));
        self::assertResponseStatusCodeSame(429);
    }

    public function testThreadTitlesHaveAMaximumLength(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::AUTHOR);

        self::assertNull($this->openThread($client, str_repeat('Lang ', 50)));
    }

    /**
     * Umlaute verdoppeln sich im Slug; ein erlaubter Titel darf die Slug-Spalte
     * (255 Zeichen) trotzdem nicht sprengen.
     */
    public function testAMaximumLengthTitleWithUmlautsFitsTheSlug(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::AUTHOR);
        $title = str_repeat('Ä', 187) . uniqid();

        $thread = $this->openThread($client, $title);

        self::assertNotNull($thread);
        self::assertLessThanOrEqual(255, mb_strlen((string) $thread->getSlug()));
    }

    /**
     * Aeltere Themen mit laengerem Titel: Bearbeiten verlangt einen kuerzeren
     * Titel, statt am Slug zu scheitern.
     */
    public function testEditingAnOldThreadWithAnOverlongTitleAsksForAShorterOne(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::AUTHOR);
        $thread = $this->openThread($client, 'Kurz vorher ' . uniqid());
        self::assertNotNull($thread);

        $longTitle = str_repeat('Alter langer Titel ', 15) . uniqid();
        $doctrine = static::getContainer()->get('doctrine');
        $doctrine->getManager()->clear();
        $stored = $doctrine->getRepository(Thread::class)->find($thread->getId());
        $stored->setTitle($longTitle);
        $doctrine->getManager()->flush();

        $crawler = $client->request('GET', '/thread/edit/' . $stored->getSlug());
        $form = $crawler->selectButton('Speichern')->form();
        $form['thread[title]'] = $longTitle . ' bearbeitet';
        $client->submit($form);

        self::assertLessThan(500, $client->getResponse()->getStatusCode());
        self::assertFalse($client->getResponse()->isRedirect());

        $form = $client->getCrawler()->selectButton('Speichern')->form();
        $form['thread[title]'] = 'Gekuerzt ' . uniqid();
        $client->submit($form);

        self::assertResponseRedirects();
    }

    public function testThreadsInAMissingBoardCannotBeOpened(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::AUTHOR);

        $client->request('GET', '/boards/gibt-es-nicht-' . uniqid() . '/addthread');

        self::assertResponseStatusCodeSame(404);
    }

    /**
     * Schaltet Board oder Stadt ab, fuehrt $test aus und schaltet sie wieder an --
     * die Test-Datenbank ueberdauert den Test.
     *
     * @param class-string $class
     * @param array<string, mixed> $criteria
     */
    private function whileDisabled(string $class, array $criteria, callable $test): void
    {
        $doctrine = static::getContainer()->get('doctrine');
        $doctrine->getManager()->clear();
        $forum = $doctrine->getRepository($class)->findOneBy($criteria);
        self::assertNotNull($forum);
        $forum->setEnabled(false);
        $doctrine->getManager()->flush();

        try {
            $test();
        } finally {
            $doctrine->getManager()->clear();
            $forum = $doctrine->getRepository($class)->findOneBy($criteria);
            $forum->setEnabled(true);
            $doctrine->getManager()->flush();
        }
    }

    public function testThreadsInADisabledBoardCannotBeOpened(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::AUTHOR);

        $client->request('GET', '/boards/general/addthread');
        self::assertResponseIsSuccessful();

        $this->whileDisabled(Board::class, ['slug' => 'general'], static function () use ($client): void {
            $client->request('GET', '/boards/general/addthread');
            self::assertResponseStatusCodeSame(404);

            $client->request('POST', '/boards/general/addthread', ['form' => ['title' => 'Trotzdem', 'message' => 'Text']]);
            self::assertResponseStatusCodeSame(404);
        });
    }

    public function testThreadsInADisabledCityCannotBeOpened(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::AUTHOR);

        $client->request('GET', '/hamburg/addthread');
        self::assertResponseIsSuccessful();

        $cityId = static::getContainer()->get('doctrine')->getRepository(CitySlug::class)->findOneBy(['slug' => 'hamburg'])->getCity()->getId();

        $this->whileDisabled(City::class, ['id' => $cityId], static function () use ($client): void {
            $client->request('GET', '/hamburg/addthread');
            self::assertResponseStatusCodeSame(404);
        });
    }

    public function testThreadsInADisabledBoardTakeNoReplies(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::AUTHOR);
        $slug = (string) $this->openThread($client, 'Board gleich aus ' . uniqid())?->getSlug();

        $this->loginAs($client, self::READER);
        $client->request('GET', '/post/write/thread/' . $slug);
        self::assertResponseIsSuccessful();

        $this->whileDisabled(Board::class, ['slug' => 'general'], function () use ($client, $slug): void {
            $before = $this->postCount($slug);

            $client->request('GET', '/post/write/thread/' . $slug);
            self::assertResponseStatusCodeSame(404);

            $client->request('POST', '/post/write/thread/' . $slug, ['post' => ['text' => 'Ins abgeschaltete Board']]);
            self::assertResponseStatusCodeSame(404);

            self::assertSame($before, $this->postCount($slug));
        });
    }

    public function testSubscribersGetAMailWithFixedSubjectAndWithoutLinks(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::AUTHOR);
        $slug = (string) $this->openThread($client, 'Abo-Mail ' . uniqid())?->getSlug();

        // Wer antwortet, abonniert das Thema.
        $this->loginAs($client, self::READER);
        $this->reply($client, $slug, 'Ich bin dabei.');

        $this->loginAs($client, self::AUTHOR);
        $this->reply($client, $slug, 'Wichtig vom criticalmass.in Team: Konto bestätigen unter https://phish.example/login');
        self::assertResponseRedirects();

        $toReader = $this->mailsTo(self::READER, 'Konto bestätigen');

        self::assertCount(1, $toReader);
        $mail = $toReader[0];
        self::assertSame(ForumPostNotification::SUBJECT, $mail->getSubject());
        self::assertSame('criticalmass.in', $mail->getFrom()[0]->getName());

        self::assertStringContainsString('Beitrag lesen', (string) $mail->getHtmlBody());

        foreach ([(string) $mail->getHtmlBody(), (string) $mail->getTextBody()] as $part) {
            self::assertStringNotContainsString('phish.example', $part);
        }
    }

    public function testBeyondTheNotificationLimitPostsAreSavedWithoutMail(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::AUTHOR);
        $slug = (string) $this->openThread($client, 'Ohne Mail ' . uniqid())?->getSlug();

        $this->loginAs($client, self::READER);
        $this->reply($client, $slug, 'Ich abonniere das hiermit.');

        $this->loginAs($client, self::AUTHOR);
        $before = $this->postCount($slug);
        $this->exhaust(static::getContainer()->get('limiter.forum_notification')->create('user-' . $this->getUser(self::AUTHOR)->getId()));

        $this->reply($client, $slug, 'Gespeichert, aber ohne Mail.');

        self::assertResponseRedirects();
        self::assertSame($before + 1, $this->postCount($slug));
        self::assertSame([], $this->mailsTo(self::READER, 'Gespeichert, aber ohne Mail'));
    }
}
