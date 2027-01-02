<?php declare(strict_types=1);

namespace App\Criticalmass\Moderation;

use App\Criticalmass\Mail\EmailNormalizer;
use App\Criticalmass\Mail\MailText;
use App\Criticalmass\Router\PostUrlGenerator;
use App\Entity\Post;
use App\Entity\PostReport;
use App\Enum\PostReportStatusEnum;
use App\Notifier\ModerationNotification;
use App\Repository\UserRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Notifier\NotifierInterface;
use Symfony\Component\Notifier\Recipient\Recipient;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Die Mails rund um eine Meldung.
 *
 * - Die Admins erfahren von jeder neuen Meldung.
 * - Wer meldet, bekommt eine Eingangsbestaetigung (Art. 16 Abs. 4 DSA) und
 *   spaeter die Entscheidung (Art. 16 Abs. 5 DSA).
 * - Wessen Beitrag entfernt wird, bekommt eine Begruendung (Art. 17 DSA).
 *
 * Eine unzustellbare Mail bricht nichts ab; sie wird protokolliert.
 *
 * Die Adresse eines Gastes ist unbestaetigt. Mails an die meldende Person
 * enthalten deshalb nichts, was jemand anders geschrieben hat -- kein Zitat des
 * Beitrags (Sicherheitspruefung F19). Sonst liesse sich ueber eine Meldung ein
 * selbst verfasster Text unter unserem Namen an eine beliebige Adresse schicken.
 * Den Beitrag benennen sie ueber seine Nummer und den Grund der Meldung
 * (Art. 16 Abs. 5 DSA). Wer mit Konto meldet, hat eine bestaetigte Adresse und
 * bekommt zusaetzlich Auszug und Link.
 * Wie viele Eingangsbestaetigungen eine solche Adresse bekommt, begrenzt der
 * PostReportController, die Zahl der Entscheidungen reportDecided().
 */
class ModerationMailer
{
    public function __construct(
        private readonly NotifierInterface $notifier,
        private readonly UserRepository $userRepository,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly LoggerInterface $logger,
        private readonly PostUrlGenerator $postUrlGenerator,
        #[Autowire('%notification.mail.sender_address%')] private readonly string $senderAddress,
        #[Target] private readonly RateLimiterFactoryInterface $reportDecisionLimiter,
    ) {
    }

    public const int QUOTE_LENGTH = 300;
    public const int EXPLANATION_LENGTH = 500;

    /**
     * Sagt den Admins Bescheid. Je Beitrag und Grund nur bei der ersten offenen
     * Meldung: Weitere Meldungen zum selben Beitrag stehen gesammelt in der
     * Moderation. Den Namen des Verfassers nennt die Mail bewusst nicht -- er
     * ist frei gewaehlt und steht in der Moderation.
     */
    public function notifyAdmins(PostReport $report): void
    {
        $reason = (string) $report->getReason()?->label();

        $paragraphs = [sprintf('Grund: %s', $reason)];

        if ($report->getExplanation()) {
            $paragraphs[] = sprintf('Erklärung: %s', MailText::excerpt($report->getExplanation(), self::EXPLANATION_LENGTH));
        }

        $paragraphs[] = sprintf('Der gemeldete Beitrag (Nr. %d):', (int) $report->getPost()->getId());

        $toAdmins = $this->notification(
            sprintf('Neue Meldung: %s', $reason),
            'Ein Beitrag wurde gemeldet',
            $paragraphs,
            $this->excerpt($report->getPost()),
            'Zur Moderation',
            $this->urlGenerator->generate('caldera_criticalmass_moderation_reports', [], UrlGeneratorInterface::ABSOLUTE_URL)
        );

        foreach ($this->userRepository->findAdmins() as $admin) {
            $this->send($toAdmins, $admin->getEmail());
        }
    }

    /**
     * Statt einzelner Mails, wenn in kurzer Zeit sehr viele Meldungen eingehen.
     */
    public function notifyAdminsOfFurtherReports(): void
    {
        $toAdmins = $this->notification(
            'Weitere Meldungen in der Moderation',
            'Es gibt weitere Meldungen',
            ['Zurzeit gehen sehr viele Meldungen ein. Zu einigen bekommst du keine eigene Mail, sie stehen in der Moderation.'],
            null,
            'Zur Moderation',
            $this->urlGenerator->generate('caldera_criticalmass_moderation_reports', [], UrlGeneratorInterface::ABSOLUTE_URL)
        );

        foreach ($this->userRepository->findAdmins() as $admin) {
            $this->send($toAdmins, $admin->getEmail());
        }
    }

    /**
     * Eingangsbestaetigung an die meldende Person (Art. 16 Abs. 4 DSA).
     */
    public function confirmReceipt(PostReport $report): void
    {
        $byAccount = null !== $report->getReporter();

        $this->send($this->notification(
            'Deine Meldung ist bei uns eingegangen',
            'Danke für deine Meldung',
            [
                sprintf('Wir haben deine Meldung zum Beitrag Nr. %d auf criticalmass.in erhalten (Grund: %s).', (int) $report->getPost()->getId(), (string) $report->getReason()?->label()),
                'Ein Mensch aus unserem Team schaut sie sich an. Sobald wir entschieden haben, bekommst du eine weitere Mail.',
                'Falls du nichts gemeldet hast, hat jemand deine Adresse angegeben. Du kannst diese Mail dann ignorieren.',
            ],
            $byAccount ? $this->excerpt($report->getPost()) : null,
            $byAccount ? 'Zum Beitrag' : null,
            $byAccount ? $this->postUrl($report->getPost()) : null
        ), $report->getContactEmail());
    }

    public function reportDecided(PostReport $report): void
    {
        $guestEmail = null === $report->getReporter() ? $report->getReporterEmail() : null;

        if (null !== $guestEmail && !$this->reportDecisionLimiter->create(EmailNormalizer::limiterKey($guestEmail))->consume()->isAccepted()) {
            $this->logger->error('Entscheidungsmail an einen Gast gedrosselt', ['report' => $report->getId()]);

            return;
        }

        $removed = PostReportStatusEnum::REMOVED === $report->getStatus();
        $withLink = !$removed && null !== $report->getReporter();

        $this->send($this->notification(
            'Wir haben über deine Meldung entschieden',
            $removed ? 'Der Beitrag wurde entfernt' : 'Der Beitrag bleibt stehen',
            [
                sprintf(
                    'Du hattest am %s den Beitrag Nr. %d auf criticalmass.in gemeldet (Grund: %s).',
                    $report->getCreatedAt()->format('d.m.Y'),
                    (int) $report->getPost()->getId(),
                    (string) $report->getReason()?->label()
                ),
                $removed
                    ? 'Wir haben den Beitrag daraufhin entfernt. Danke, dass du uns darauf aufmerksam gemacht hast.'
                    : 'Wir haben uns den Beitrag angesehen und keinen Grund gefunden, ihn zu entfernen. Er bleibt deshalb sichtbar.',
                'Wenn du die Entscheidung für falsch hältst, erreichst du uns über die Kontaktangaben im Impressum.',
            ],
            $withLink ? $this->excerpt($report->getPost()) : null,
            $withLink ? 'Zum Beitrag' : null,
            $withLink ? $this->postUrl($report->getPost()) : null
        ), $report->getContactEmail());
    }

    public function postRemoved(Post $post, PostReport $report): void
    {
        $this->send($this->notification(
            'Dein Beitrag auf criticalmass.in wurde entfernt',
            'Dein Beitrag wurde entfernt',
            [
                sprintf('Dein Beitrag vom %s ist nicht mehr sichtbar. Er wurde uns gemeldet (Grund: %s), und ein Mensch aus unserem Team hat ihn geprüft; die Entscheidung ist nicht automatisiert gefallen.', $post->getDateTime()->format('d.m.Y'), (string) $report->getReason()?->label()),
                sprintf('Begründung: %s', (string) $report->getDecisionNote()),
                'Wenn du die Entscheidung für falsch hältst, kannst du widersprechen: Schreib uns über die Kontaktangaben im Impressum. Außerdem steht dir der Rechtsweg offen.',
            ],
            $this->excerpt($post),
            'Impressum',
            $this->urlGenerator->generate('caldera_criticalmass_static_display', ['slug' => 'impress'], UrlGeneratorInterface::ABSOLUTE_URL)
        ), $post->getUser()?->getEmail());
    }

    /**
     * @param list<string> $paragraphs
     */
    private function notification(string $subject, string $heading, array $paragraphs, ?string $quote, ?string $buttonLabel, ?string $buttonUrl): ModerationNotification
    {
        return new ModerationNotification($subject, $heading, $paragraphs, $quote, $buttonLabel, $buttonUrl, $this->senderAddress);
    }

    private function send(ModerationNotification $notification, ?string $email): void
    {
        if (null === $email || '' === $email) {
            return;
        }

        try {
            $this->notifier->send($notification, new Recipient($email));
        } catch (\Throwable $exception) {
            $this->logger->error('Moderations-Mail konnte nicht zugestellt werden', [
                'subject' => $notification->getSubject(),
                'exception' => $exception,
            ]);
        }
    }

    private function postUrl(Post $post): string
    {
        return $this->postUrlGenerator->generate($post, UrlGeneratorInterface::ABSOLUTE_URL);
    }

    private function excerpt(Post $post): string
    {
        return MailText::excerpt($post->getText(), self::QUOTE_LENGTH);
    }
}
