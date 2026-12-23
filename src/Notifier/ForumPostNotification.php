<?php declare(strict_types=1);

namespace App\Notifier;

use App\Criticalmass\Mail\MailText;
use App\Entity\Post;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mime\Address;
use Symfony\Component\Notifier\Message\EmailMessage;
use Symfony\Component\Notifier\Notification\EmailNotificationInterface;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\Recipient\EmailRecipientInterface;

/**
 * Hinweis an Abonnenten, dass es in einem Thema einen neuen Beitrag gibt.
 *
 * Die Mail geht unter unserem Namen an Leute, die der Verfasser nicht kennt.
 * Was er geschrieben hat, darf sie deshalb nicht wie eine Nachricht von
 * criticalmass.in aussehen lassen (Sicherheitspruefung G9): Betreff und
 * Absendername sind fest, Thementitel und Auszug kommen nur gekuerzt und ohne
 * Links vor, der Name des Verfassers gar nicht. Gelesen wird auf der Seite.
 */
class ForumPostNotification extends Notification implements EmailNotificationInterface
{
    public const string SUBJECT = 'Neuer Beitrag in einem abonnierten Thema';
    public const int TITLE_LENGTH = 80;
    public const int EXCERPT_LENGTH = 140;

    public function __construct(
        private readonly Post $post,
        private readonly string $threadTitle,
        private readonly string $postUrl,
        private readonly string $settingsUrl,
        private readonly string $senderAddress = 'noreply@criticalmass.in'
    ) {
        parent::__construct(self::SUBJECT, ['email']);
    }

    public function asEmailMessage(EmailRecipientInterface $recipient, ?string $transport = null): ?EmailMessage
    {
        $email = (new TemplatedEmail())
            ->from(new Address($this->senderAddress, 'criticalmass.in'))
            ->to(MailText::recipient($recipient->getEmail()))
            ->subject(self::SUBJECT)
            ->htmlTemplate('email/forum_post.html.twig')
            ->textTemplate('email/forum_post.txt.twig')
            ->context([
                'threadTitle' => MailText::excerpt($this->threadTitle, self::TITLE_LENGTH),
                'excerpt' => MailText::excerpt($this->post->getText(), self::EXCERPT_LENGTH),
                'postUrl' => $this->postUrl,
                'settingsUrl' => $this->settingsUrl,
            ]);

        return new EmailMessage($email);
    }
}
