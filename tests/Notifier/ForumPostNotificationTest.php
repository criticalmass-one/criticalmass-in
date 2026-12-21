<?php declare(strict_types=1);

namespace Tests\Notifier;

use App\Criticalmass\Mail\MailText;
use App\Entity\Post;
use App\Entity\User;
use App\Notifier\ForumPostNotification;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Notifier\Recipient\Recipient;

/**
 * Sicherheitspruefung G9: Ein Forenbeitrag darf nicht als Mail von
 * criticalmass.in mit frei gewaehltem Betreff und Absender auftreten.
 */
class ForumPostNotificationTest extends TestCase
{
    private function mailFor(string $title, string $text, string $authorName = 'criticalmass.in Team'): TemplatedEmail
    {
        $post = (new Post())
            ->setText($text)
            ->setUser((new User())->setUsername($authorName));

        $notification = new ForumPostNotification($post, $title, 'https://criticalmass.in/boards/x/thread/y#post-1', 'https://criticalmass.in/forum/abos');
        $message = $notification->asEmailMessage(new Recipient('leser@example.org'));

        self::assertNotNull($message);
        $email = $message->getMessage();
        self::assertInstanceOf(TemplatedEmail::class, $email);

        return $email;
    }

    public function testSubjectAndSenderAreFixed(): void
    {
        $email = $this->mailFor('Wichtig: Dein Konto muss bis 31.12. bestätigt werden', 'Text');

        self::assertSame(ForumPostNotification::SUBJECT, $email->getSubject());
        self::assertStringNotContainsString('Konto', (string) $email->getSubject());
        self::assertSame('criticalmass.in', $email->getFrom()[0]->getName());
    }

    public function testTheAuthorNameIsNotPartOfTheMail(): void
    {
        $email = $this->mailFor('Titel', 'Text', 'Support-Team criticalmass.in');

        self::assertArrayNotHasKey('authorName', $email->getContext());
        self::assertStringNotContainsString('Support-Team', implode(' ', array_map('strval', $email->getContext())));
    }

    public function testTheExcerptIsShortAndWithoutLinks(): void
    {
        $email = $this->mailFor(
            'Bitte bestätigen: https://phish.example/titel',
            'Dein Konto wird gesperrt. Jetzt bestätigen: https://phish.example/login ' . str_repeat('bla ', 200)
        );
        $context = $email->getContext();

        self::assertStringNotContainsString('phish.example', $context['excerpt']);
        self::assertStringNotContainsString('phish.example', $context['threadTitle']);
        self::assertStringContainsString(MailText::LINK_PLACEHOLDER, $context['excerpt']);
        self::assertLessThanOrEqual(ForumPostNotification::EXCERPT_LENGTH, mb_strlen($context['excerpt']));
        self::assertSame('https://criticalmass.in/boards/x/thread/y#post-1', $context['postUrl']);
        self::assertSame('email/forum_post.txt.twig', $email->getTextTemplate());
    }

    public function testLongTitlesAreShortened(): void
    {
        $context = $this->mailFor(str_repeat('Lang ', 100), 'Text')->getContext();

        self::assertLessThanOrEqual(ForumPostNotification::TITLE_LENGTH, mb_strlen($context['threadTitle']));
    }
}
