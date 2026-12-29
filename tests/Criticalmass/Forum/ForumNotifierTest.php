<?php declare(strict_types=1);

namespace Tests\Criticalmass\Forum;

use App\Criticalmass\Forum\ForumNotifier;
use App\Criticalmass\Router\ObjectRouterInterface;
use App\Entity\Board;
use App\Entity\City;
use App\Entity\Post;
use App\Entity\Thread;
use App\Entity\User;
use App\Repository\ForumSubscriptionRepository;
use App\Repository\PostRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Notifier\NotifierInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class ForumNotifierTest extends TestCase
{
    private int $nextUserId = 1;

    private function user(string $email, bool $wantsMails = true): User
    {
        $user = new User();
        $user->setEmail($email)->setForumNotifications($wantsMails);

        // Ohne Id greift die Entdopplung nicht — Doctrine vergibt sie sonst.
        $reflection = new \ReflectionProperty(User::class, 'id');
        $reflection->setValue($user, $this->nextUserId++);

        return $user;
    }

    /**
     * @param list<User> $subscribers
     */
    private function notifier(array $subscribers, ?NotifierInterface $mailNotifier = null, int $mailLimit = 10): ForumNotifier
    {
        $subscriptionRepository = $this->createMock(ForumSubscriptionRepository::class);
        $subscriptionRepository->method('findSubscribersForThread')->willReturn($subscribers);

        $objectRouter = $this->createMock(ObjectRouterInterface::class);
        $objectRouter->method('generate')->willReturn('https://criticalmass.in/boards/x/thread/y');

        return new ForumNotifier(
            $subscriptionRepository,
            $this->createMock(PostRepository::class),
            $mailNotifier ?? $this->createMock(NotifierInterface::class),
            $objectRouter,
            $this->createMock(UrlGeneratorInterface::class),
            new NullLogger(),
            'noreply@criticalmass.in',
            new RateLimiterFactory(['id' => 'forum_notification', 'policy' => 'sliding_window', 'limit' => $mailLimit, 'interval' => '1 hour'], new InMemoryStorage()),
        );
    }

    private function countingNotifier(int &$sent): NotifierInterface
    {
        $notifier = $this->createMock(NotifierInterface::class);
        $notifier->method('send')->willReturnCallback(static function () use (&$sent): void {
            ++$sent;
        });

        return $notifier;
    }

    private function postIn(Thread $thread, ?User $author): Post
    {
        $post = new Post();
        $post->setThread($thread);

        if (null !== $author) {
            $post->setUser($author);
        }

        return $post;
    }

    public function testSubscribersAreNotified(): void
    {
        $thread = new Thread();
        $reader = $this->user('leser@example.org');

        $recipients = $this->notifier([$reader])->recipients($this->postIn($thread, $this->user('autor@example.org')));

        self::assertSame([$reader], $recipients);
    }

    public function testTheAuthorDoesNotGetAMailAboutTheirOwnPost(): void
    {
        $author = $this->user('autor@example.org');
        $thread = new Thread();

        $recipients = $this->notifier([$author])->recipients($this->postIn($thread, $author));

        self::assertSame([], $recipients);
    }

    public function testEveryoneIsNotifiedOnlyOnce(): void
    {
        $reader = $this->user('leser@example.org');

        // Dasselbe Konto ueber Thema und Forum zugleich abonniert.
        $recipients = $this->notifier([$reader, $reader])
            ->recipients($this->postIn(new Thread(), $this->user('autor@example.org')));

        self::assertCount(1, $recipients);
    }

    public function testSwitchedOffNotificationsAreRespected(): void
    {
        $reader = $this->user('stillleser@example.org', false);

        $recipients = $this->notifier([$reader])
            ->recipients($this->postIn(new Thread(), $this->user('autor@example.org')));

        self::assertSame([], $recipients, 'Der Hauptschalter im Konto schlaegt das Abonnement.');
    }

    public function testAccountsWithoutMailAddressAreSkipped(): void
    {
        $reader = new User();
        $reader->setForumNotifications(true);

        $recipients = $this->notifier([$reader])
            ->recipients($this->postIn(new Thread(), $this->user('autor@example.org')));

        self::assertSame([], $recipients);
    }

    public function testCommentsOutsideAThreadNotifyNobody(): void
    {
        $post = new Post();

        // Kommentare an Touren, Staedten und Fotos gehoeren zu keinem Thema.
        self::assertSame([], $this->notifier([$this->user('leser@example.org')])->recipients($post));
    }

    public function testWithdrawnThreadsSendNoMail(): void
    {
        $sent = 0;
        $thread = (new Thread())->setEnabled(false);

        $this->notifier([$this->user('leser@example.org')], $this->countingNotifier($sent))
            ->notifyAboutPost($this->postIn($thread, $this->user('autor@example.org')));

        self::assertSame(0, $sent, 'Zu zurueckgezogenen Themen gehen keine Mails mehr raus (F26).');
    }

    public function testThreadsInADisabledBoardSendNoMail(): void
    {
        $sent = 0;
        $thread = (new Thread())->setBoard((new Board())->setEnabled(false));

        $this->notifier([$this->user('leser@example.org')], $this->countingNotifier($sent))
            ->notifyAboutPost($this->postIn($thread, $this->user('autor@example.org')));

        self::assertSame(0, $sent, 'Aus abgeschalteten Boards gehen keine Mails raus (F26).');
    }

    public function testThreadsInADisabledCitySendNoMail(): void
    {
        $sent = 0;
        $thread = (new Thread())->setCity((new City())->setEnabled(false));

        $this->notifier([$this->user('leser@example.org')], $this->countingNotifier($sent))
            ->notifyAboutPost($this->postIn($thread, $this->user('autor@example.org')));

        self::assertSame(0, $sent);
    }

    public function testWithdrawnPostsSendNoMail(): void
    {
        $sent = 0;
        $post = $this->postIn(new Thread(), $this->user('autor@example.org'));
        $post->setEnabled(false);

        $this->notifier([$this->user('leser@example.org')], $this->countingNotifier($sent))->notifyAboutPost($post);

        self::assertSame(0, $sent);
    }

    public function testAnAuthorTriggersOnlyALimitedNumberOfMailRounds(): void
    {
        $sent = 0;
        $author = $this->user('autor@example.org');
        $notifier = $this->notifier([$this->user('leser@example.org')], $this->countingNotifier($sent), 2);
        $thread = new Thread();

        for ($i = 0; $i < 5; ++$i) {
            $notifier->notifyAboutPost($this->postIn($thread, $author));
        }

        self::assertSame(2, $sent, 'Ab der Grenze von forum_notification wird gespeichert, aber nicht gemailt (F26/G9).');
    }

    public function testEnabledPostsStillNotifySubscribers(): void
    {
        $sent = 0;

        $this->notifier([$this->user('leser@example.org'), $this->user('zweite@example.org')], $this->countingNotifier($sent))
            ->notifyAboutPost($this->postIn(new Thread(), $this->user('autor@example.org')));

        self::assertSame(2, $sent);
    }
}
