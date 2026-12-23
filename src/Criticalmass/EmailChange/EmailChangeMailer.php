<?php declare(strict_types=1);

namespace App\Criticalmass\EmailChange;

use App\Notifier\ModerationNotification;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Notifier\NotifierInterface;
use Symfony\Component\Notifier\Recipient\Recipient;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class EmailChangeMailer
{
    public function __construct(
        private readonly NotifierInterface $notifier,
        private readonly UrlGeneratorInterface $urlGenerator,
        #[Autowire('%notification.mail.sender_address%')] private readonly string $senderAddress,
    ) {
    }

    public function sendConfirmation(string $newEmail, string $token): void
    {
        $this->send(
            $newEmail,
            'Bestätige deine neue E-Mail-Adresse',
            [
                'Mit dieser Adresse willst du dich künftig auf criticalmass.in anmelden. Bestätige sie bitte über den Button.',
                'Der Link ist eine Stunde gültig. Öffne ihn dort, wo du angemeldet bist.',
                'Falls du das nicht angefordert hast, kannst du diese E-Mail ignorieren.',
            ],
            'Adresse bestätigen',
            $this->urlGenerator->generate('criticalmass_user_usermanagement_confirmemail', ['token' => $token], UrlGeneratorInterface::ABSOLUTE_URL),
        );
    }

    public function sendAlreadyInUse(string $email): void
    {
        $this->send(
            $email,
            'Zu dieser E-Mail-Adresse gibt es schon ein Konto',
            [
                'Jemand wollte diese Adresse in einem anderen Konto auf criticalmass.in eintragen. Das geht nicht, weil es dazu schon ein Konto gibt. Geändert wurde nichts.',
                'Falls du das warst: Melde dich mit dieser Adresse an, um das vorhandene Konto zu benutzen.',
            ],
        );
    }

    public function sendChanged(string $oldEmail): void
    {
        $this->send(
            $oldEmail,
            'Deine E-Mail-Adresse wurde geändert',
            [
                'Für dein Konto auf criticalmass.in gilt jetzt eine andere E-Mail-Adresse. Mit dieser hier kannst du dich dort nicht mehr anmelden.',
                'Falls du das nicht warst, antworte bitte sofort auf diese E-Mail.',
            ],
        );
    }

    /**
     * @param list<string> $paragraphs
     */
    private function send(string $email, string $subject, array $paragraphs, ?string $buttonLabel = null, ?string $buttonUrl = null): void
    {
        $this->notifier->send(
            new ModerationNotification($subject, $subject, $paragraphs, null, $buttonLabel, $buttonUrl, $this->senderAddress),
            new Recipient($email),
        );
    }
}
