<?php declare(strict_types=1);

namespace App\Security\Webauthn;

use App\Entity\User;
use App\Notifier\ModerationNotification;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Notifier\NotifierInterface;
use Symfony\Component\Notifier\Recipient\Recipient;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Sagt dem Konto Bescheid, wenn ein Passkey dazukommt. Eine unzustellbare Mail bricht
 * das Einrichten nicht ab.
 */
class PasskeyMailer
{
    public function __construct(
        private readonly NotifierInterface $notifier,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly LoggerInterface $logger,
        #[Autowire('%notification.mail.sender_address%')] private readonly string $senderAddress,
    ) {
    }

    public function added(User $user): void
    {
        if (!$user->hasMailLogin()) {
            return;
        }

        $subject = 'Neuer Passkey für dein Konto';

        try {
            $this->notifier->send(new ModerationNotification(
                $subject,
                $subject,
                [
                    'Für dein Konto auf criticalmass.in wurde ein Passkey eingerichtet. Damit kann man sich ohne E-Mail anmelden.',
                    'Falls du das nicht warst: Lösche den Passkey und melde dich danach auf allen anderen Geräten ab.',
                ],
                null,
                'Zu deinen Passkeys',
                $this->urlGenerator->generate('criticalmass_user_profile_passkey_list', [], UrlGeneratorInterface::ABSOLUTE_URL),
                $this->senderAddress,
            ), new Recipient((string) $user->getEmail()));
        } catch (\Throwable $exception) {
            $this->logger->error('Passkey mail could not be sent.', ['exception' => $exception]);
        }
    }
}
