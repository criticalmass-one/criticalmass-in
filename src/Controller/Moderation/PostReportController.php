<?php declare(strict_types=1);

namespace App\Controller\Moderation;

use App\Criticalmass\RateLimit\ClientNetwork;
use App\Controller\AbstractController;
use App\Criticalmass\Captcha\CaptchaInterface;
use App\Criticalmass\Image\HiddenPhoto\PhotoViewAccess;
use App\Criticalmass\Mail\EmailNormalizer;
use App\Criticalmass\Moderation\ModerationMailer;
use App\Criticalmass\Router\PostUrlGenerator;
use App\Entity\Post;
use App\Entity\PostReport;
use App\Entity\User;
use App\Form\Type\PostReportType;
use App\Repository\PostReportRepository;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Beitraege melden.
 *
 * Melden kann jeder, auch ohne Konto (Art. 16 DSA). Gaeste hinterlassen eine
 * Adresse und loesen ein Captcha.
 *
 * Die Adresse eines Gastes ist unbestaetigt, jede Meldung schickt ihr aber eine
 * Mail (Sicherheitspruefung F19). Deshalb: je Adresse, Beitrag und Grund nur
 * eine offene Meldung, Eingangsbestaetigungen je Adresse gedrosselt (report_receipt)
 * und ohne fremden Text (ModerationMailer). Die Admins hoeren je Beitrag und
 * Grund nur von der ersten offenen Meldung: Kommt zu einer offenen Spam-Meldung
 * eine wegen rechtswidriger Inhalte hinzu, erfahren sie davon.
 */
class PostReportController extends AbstractController
{
    public function __construct(
        ManagerRegistry $managerRegistry,
        private readonly PostReportRepository $reportRepository,
        private readonly PostUrlGenerator $postUrlGenerator,
        private readonly ModerationMailer $mailer,
        private readonly CaptchaInterface $captcha,
        private readonly PhotoViewAccess $photoViewAccess,
        #[Target] private readonly RateLimiterFactoryInterface $postReportLimiter,
        #[Target] private readonly RateLimiterFactoryInterface $postReportAttemptLimiter,
        #[Target] private readonly RateLimiterFactoryInterface $reportReceiptLimiter,
        #[Target] private readonly RateLimiterFactoryInterface $reportReceiptGlobalLimiter,
        #[Target] private readonly RateLimiterFactoryInterface $postReportMailLimiter,
        #[Target] private readonly RateLimiterFactoryInterface $postReportMailSummaryLimiter,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct($managerRegistry);
    }

    #[Route('/post/{postId}/report', requirements: ['postId' => '\d+'], name: 'caldera_criticalmass_post_report', priority: 120)]
    public function reportAction(
        Request $request,
        #[MapEntity(mapping: ['postId' => 'id'])] Post $post
    ): Response {
        if (!$this->isVisibleHere($post)) {
            throw $this->createNotFoundException('Dieser Beitrag ist nicht mehr sichtbar.');
        }

        $postUrl = $this->postUrlGenerator->generate($post);

        /** @var User|null $user */
        $user = $this->getUser();

        if (null !== $user && $user === $post->getUser()) {
            $this->addFlash('info', 'Eigene Beiträge kannst du nicht melden, aber bearbeiten oder zurückziehen.');

            return $this->redirect($postUrl);
        }

        if (null !== $user && $this->reportRepository->hasOpenReportBy($post, $user)) {
            $this->addFlash('info', 'Du hast diesen Beitrag schon gemeldet. Wir melden uns, sobald wir entschieden haben.');

            return $this->redirect($postUrl);
        }

        $report = (new PostReport($post))->setReporter($user);
        $form = $this->createForm(PostReportType::class, $report, ['guest' => null === $user]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            // Vor dem Captcha: Jede Pruefung fragt den Captcha-Server.
            if (null === $user && !$this->postReportAttemptLimiter->create(ClientNetwork::of($request))->consume()->isAccepted()) {
                $this->addFlash('danger', 'Zu viele Versuche. Bitte versuche es später noch einmal.');

                return $this->render('Moderation/report.html.twig', [
                    'post' => $post,
                    'postUrl' => $postUrl,
                    'form' => $form,
                ], new Response(status: Response::HTTP_TOO_MANY_REQUESTS));
            }

            if (null === $user && !$this->captcha->checkCaptcha($request)) {
                $this->addFlash('danger', 'Die Prüfung, ob du ein Mensch bist, hat nicht geklappt. Bitte versuche es noch einmal.');

                return $this->render('Moderation/report.html.twig', ['post' => $post, 'postUrl' => $postUrl, 'form' => $form]);
            }

            $limiterKey = null !== $user ? 'user-' . $user->getId() : 'ip-' . ClientNetwork::of($request);

            if (!$this->postReportLimiter->create($limiterKey)->consume()->isAccepted()) {
                $this->addFlash('danger', 'Du hast in der letzten Stunde schon viele Beiträge gemeldet. Bitte versuche es später noch einmal.');

                return $this->redirect($postUrl);
            }

            $guestEmail = null === $user ? (string) $report->getReporterEmail() : null;
            $reason = $report->getReason();

            if (null !== $guestEmail && null !== $reason
                && $this->reportRepository->hasOpenGuestReportByEmail($post, $guestEmail, $reason)) {
                // Gespeichert wird nichts, die Antwort ist dieselbe wie bei einer
                // neuen Meldung: Die Adresse ist unbestaetigt, und wer gemeldet
                // hat, erfaehrt niemand.
                return $this->reportAccepted($postUrl);
            }

            $adminsKnow = null !== $reason
                && $this->reportRepository->hasOpenReportWithReason($post, $reason);

            $em = $this->managerRegistry->getManager();
            $em->persist($report);
            $em->flush();

            if (!$adminsKnow) {
                if ($this->postReportMailLimiter->create('all')->consume()->isAccepted()) {
                    $this->mailer->notifyAdmins($report);
                } else {
                    // error: Warnungen allein schreibt prod nicht ins Log (fingers_crossed).
                    $this->logger->error('Mails ueber neue Meldungen gedrosselt', ['report' => $report->getId()]);

                    // Stellvertretend fuer alle ausgelassenen eine Sammelmail je Stunde.
                    if ($this->postReportMailSummaryLimiter->create('all')->consume()->isAccepted()) {
                        $this->mailer->notifyAdminsOfFurtherReports();
                    }
                }
            }

            // Konten haben eine bestaetigte Adresse; die eines Gastes bekommt nur
            // ein paar Bestaetigungen am Tag, egal wer meldet.
            if (null === $guestEmail || $this->mayConfirmToGuest($guestEmail)) {
                $this->mailer->confirmReceipt($report);
            }

            return $this->reportAccepted($postUrl);
        }

        return $this->render('Moderation/report.html.twig', [
            'post' => $post,
            'postUrl' => $postUrl,
            'form' => $form,
        ]);
    }

    /**
     * Oeffentlich sichtbar, oder ein Kommentar an einem Foto einer Tour mit
     * eingeschraenktem Fotozugriff, das angemeldete Personen sehen.
     */
    private function isVisibleHere(Post $post): bool
    {
        if ($post->isPubliclyVisible()) {
            return true;
        }

        $photo = $post->getPhoto();

        return $post->getEnabled()
            && null !== $photo
            && $photo->isEnabled()
            && !$photo->isDeleted()
            && $this->photoViewAccess->mayView($photo);
    }

    private function mayConfirmToGuest(string $email): bool
    {
        if (!$this->reportReceiptLimiter->create(EmailNormalizer::limiterKey($email))->consume()->isAccepted()) {
            return false;
        }

        if (!$this->reportReceiptGlobalLimiter->create('all')->consume()->isAccepted()) {
            $this->logger->error('Eingangsbestaetigungen an Gaeste gedrosselt');

            return false;
        }

        return true;
    }

    private function reportAccepted(string $postUrl): Response
    {
        $this->addFlash('success', 'Danke für deine Meldung. Ein Mensch aus unserem Team schaut sich den Beitrag an.');

        return $this->redirect($postUrl);
    }
}
