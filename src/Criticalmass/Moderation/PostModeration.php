<?php declare(strict_types=1);

namespace App\Criticalmass\Moderation;

use App\Criticalmass\Forum\ContentWithdrawal;
use App\Criticalmass\Mail\EmailNormalizer;
use App\Entity\Post;
use App\Entity\PostReport;
use App\Entity\User;
use App\Enum\PostReportStatusEnum;
use App\Repository\PostReportRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Entscheidet ueber gemeldete Beitraege.
 *
 * Entschieden wird pro Beitrag, nicht pro Meldung: Haben drei Leute denselben
 * Beitrag gemeldet, schliesst eine Entscheidung alle drei Meldungen.
 */
class PostModeration
{
    public function __construct(
        private readonly PostReportRepository $reportRepository,
        private readonly ContentWithdrawal $contentWithdrawal,
        private readonly ModerationMailer $mailer,
        private readonly ManagerRegistry $registry
    ) {
    }

    /**
     * Kennung der Fassung eines Beitrags. Entschieden wird nur ueber die Fassung,
     * die in der Liste stand.
     */
    public static function version(Post $post): string
    {
        return hash('sha256', (string) $post->getText());
    }

    /**
     * Nimmt den Beitrag aus der Anzeige. Ist er der erste Beitrag eines Themas,
     * geht das ganze Thema mit — ein Thema ohne Anfang ergibt keinen Sinn, und
     * genauso handhabt es das Forum beim Zurueckziehen.
     *
     * @return int Zahl der geschlossenen Meldungen
     */
    public function remove(Post $post, User $moderator, string $reason): int
    {
        // Entfernt wird nur auf eine Meldung hin; dafuer gibt es sonst das Zurueckziehen.
        if ([] === $this->reportRepository->findOpenForPost($post)) {
            return 0;
        }

        $thread = $post->getThread();

        // Das Thema nimmt seine Beitraege mit; den ersten Beitrag zusaetzlich
        // einzeln zurueckzuziehen, wuerde die Zaehler doppelt senken.
        if (null !== $thread && $thread->getFirstPost() === $post) {
            $this->contentWithdrawal->withdrawThread($thread);
        } else {
            $this->contentWithdrawal->withdrawPost($post);
        }

        $reports = $this->decide($post, PostReportStatusEnum::REMOVED, $moderator, $reason);

        if ([] !== $reports) {
            $this->mailer->postRemoved($post, $reports[0]);
        }

        return count($reports);
    }

    /**
     * Laesst den Beitrag stehen. Geschlossen werden die Meldungen bis $lastReportId;
     * was danach kam, bleibt offen.
     *
     * @return int Zahl der geschlossenen Meldungen
     */
    public function dismiss(Post $post, User $moderator, int $lastReportId, ?string $note = null): int
    {
        return count($this->decide($post, PostReportStatusEnum::DISMISSED, $moderator, $note, $lastReportId));
    }

    /**
     * @return list<PostReport>
     */
    private function decide(Post $post, PostReportStatusEnum $status, User $moderator, ?string $note, ?int $lastReportId = null): array
    {
        $reports = $this->reportRepository->findOpenForPost($post, $lastReportId);

        foreach ($reports as $report) {
            $report->decide($status, $moderator, $note);
        }

        $this->registry->getManager()->flush();

        $informed = [];

        foreach ($reports as $report) {
            // Ein Gast kann denselben Beitrag aus mehreren Gruenden gemeldet haben;
            // die Entscheidung bekommt sein Postfach einmal.
            if (null === $report->getReporter() && null !== $report->getReporterEmail()) {
                $mailbox = EmailNormalizer::limiterKey($report->getReporterEmail());

                if (isset($informed[$mailbox])) {
                    continue;
                }

                $informed[$mailbox] = true;
            }

            $this->mailer->reportDecided($report);
        }

        return $reports;
    }
}
