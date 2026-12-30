<?php declare(strict_types=1);

namespace App\Controller\Ride;

use App\Criticalmass\Statistic\ParticipantEstimateWriter;
use App\Criticalmass\Captcha\CaptchaInterface;
use App\Criticalmass\RateLimit\ClientNetwork;
use App\Criticalmass\Router\ObjectRouterInterface;
use App\Event\RideEstimate\RideEstimateCreatedEvent;
use App\Event\RideEstimate\RideEstimateDeletedEvent;
use App\Event\RideEstimate\RideEstimateUpdatedEvent;
use App\Controller\AbstractController;
use App\Entity\Ride;
use App\Entity\RideEstimate;
use App\Entity\User;
use App\Form\Type\RideEstimateEditType;
use App\Form\Type\RideEstimateType;
use App\Repository\RideEstimateRepository;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class RideEstimateController extends AbstractController
{
    #[IsGranted('ROLE_USER')]
    #[Route(
        '/{citySlug}/{rideIdentifier}/addestimate',
        name: 'caldera_criticalmass_ride_addestimate',
        priority: 60
    )]
    public function addestimateAction(
        Request $request,
        Ride $ride,
        RideEstimateRepository $rideEstimateRepository,
        EventDispatcherInterface $eventDispatcher,
        ObjectRouterInterface $objectRouter,
        ParticipantEstimateWriter $estimateWriter,
        ?UserInterface $user = null
    ): Response {
        $rideEstimate = $this->draftEstimate($rideEstimateRepository, $ride, $user);

        $estimateForm = $this->createForm(RideEstimateType::class, $rideEstimate, [
            'action' => $objectRouter->generate($ride, 'caldera_criticalmass_ride_addestimate')
        ]);

        $estimateForm->handleRequest($request);

        if ($estimateForm->isSubmitted() && $estimateForm->isValid()) {
            $this->saveEstimate($rideEstimate, $ride, $estimateWriter, $eventDispatcher);
        }

        return $this->redirect($objectRouter->generate($ride));
    }

    #[Route(
        '/{citySlug}/{rideIdentifier}/anonymousestimate',
        name: 'caldera_criticalmass_ride_addestimate_anonymous',
        priority: 60
    )]
    public function anonymousestimateAction(
        Request $request,
        Ride $ride,
        RideEstimateRepository $rideEstimateRepository,
        EventDispatcherInterface $eventDispatcher,
        ObjectRouterInterface $objectRouter,
        #[Target] RateLimiterFactoryInterface $rideEstimateGuestLimiter,
        #[Target] RateLimiterFactoryInterface $rideEstimateGuestRideLimiter,
        #[Target] RateLimiterFactoryInterface $rideEstimateGuestRideWideLimiter,
        #[Target] RateLimiterFactoryInterface $rideEstimateGuestRideTotalLimiter,
        #[Target] RateLimiterFactoryInterface $rideEstimateGuestAttemptLimiter,
        CaptchaInterface $captcha,
        ParticipantEstimateWriter $estimateWriter,
        ?UserInterface $user = null
    ): Response {
        $rideEstimate = $this->draftEstimate($rideEstimateRepository, $ride, $this->getUser());

        $estimateForm = $this->createForm(RideEstimateType::class, $rideEstimate, [
            'action' => $objectRouter->generate($ride, 'caldera_criticalmass_ride_addestimate_anonymous')
        ]);

        $estimateForm->handleRequest($request);

        if ($estimateForm->isSubmitted() && $estimateForm->isValid()) {
            // Jede Gast-Abgabe ist eine eigene Zeile im Mittelwert der Tour (F12).
            // Angemeldete Konten haben je Tour nur eine Schaetzung und brauchen das nicht.
            if (!$this->getUser() instanceof User) {
                $ip = ClientNetwork::of($request);
                $hourly = $rideEstimateGuestLimiter->create('ip-' . $ip);
                $rideWide = $rideEstimateGuestRideWideLimiter->create(sprintf('ip-%s-ride-%d', ClientNetwork::wide($request), $ride->getId()));
                $rideTotal = $rideEstimateGuestRideTotalLimiter->create(sprintf('ride-%d', $ride->getId()));

                // Erst nachsehen, ob Stundeneimer und gemeinsame Grenzen der Tour noch etwas
                // hergeben, und nur dann die Marke der Tour verbrauchen — sonst kostete
                // eine abgelehnte Abgabe die Tagesmarke, ohne dass etwas gespeichert wurde.
                if ($hourly->consume(0)->getRemainingTokens() < 1) {
                    $this->addFlash('danger', 'Von hier aus wurden in der letzten Stunde schon viele Schätzungen abgegeben. Bitte versuche es später noch einmal.');

                    return $this->redirect($objectRouter->generate($ride));
                }

                if ($rideWide->consume(0)->getRemainingTokens() < 1 || $rideTotal->consume(0)->getRemainingTokens() < 1) {
                    return $this->rejectFullRide($objectRouter->generate($ride));
                }

                // Vor dem Captcha: Jede Pruefung fragt den Captcha-Server.
                if (!$rideEstimateGuestAttemptLimiter->create($ip)->consume()->isAccepted()) {
                    $this->addFlash('danger', 'Zu viele Versuche. Bitte versuche es später noch einmal.');

                    return $this->renderAnonymousForm($estimateForm, $ride, Response::HTTP_TOO_MANY_REQUESTS);
                }

                if (!$captcha->checkCaptcha($request)) {
                    $this->addFlash('danger', 'Die Prüfung, ob du ein Mensch bist, hat nicht geklappt. Bitte versuche es noch einmal.');

                    return $this->renderAnonymousForm($estimateForm, $ride);
                }

                if (!$rideEstimateGuestRideLimiter->create(sprintf('ip-%s-ride-%d', $ip, $ride->getId()))->consume()->isAccepted()) {
                    $this->addFlash('danger', 'Von hier aus wurden für diese Tour heute schon Schätzungen abgegeben. Bitte versuche es morgen noch einmal.');

                    return $this->redirect($objectRouter->generate($ride));
                }

                if (!$rideWide->consume()->isAccepted() || !$rideTotal->consume()->isAccepted()) {
                    return $this->rejectFullRide($objectRouter->generate($ride));
                }

                $hourly->consume();
                $rideEstimate->setSource(RideEstimate::SOURCE_GUEST);
            }

            $this->saveEstimate($rideEstimate, $ride, $estimateWriter, $eventDispatcher);

            return $this->redirect($objectRouter->generate($ride));
        }

        return $this->renderAnonymousForm($estimateForm, $ride);
    }

    private function renderAnonymousForm(FormInterface $estimateForm, Ride $ride, int $status = Response::HTTP_OK): Response
    {
        return $this->render('RideEstimate/anonymous.html.twig', [
            'estimateForm' => $estimateForm->createView(),
            'ride' => $ride,
        ], new Response(status: $status));
    }

    private function rejectFullRide(string $rideUrl): Response
    {
        $this->addFlash('danger', 'Für diese Tour wurden heute schon viele Schätzungen ohne Anmeldung abgegeben. Bitte melde dich an oder versuche es morgen noch einmal.');

        return $this->redirect($rideUrl);
    }

    #[IsGranted('edit', 'rideEstimate')]
    #[Route(
        '/{citySlug}/{rideIdentifier}/editestimate/{estimateId}',
        name: 'caldera_criticalmass_ride_editestimate',
        requirements: ['estimateId' => '\d+'],
        priority: 60
    )]
    public function editAction(
        Request $request,
        #[MapEntity(id: 'estimateId')] RideEstimate $rideEstimate,
        Ride $ride,
        EventDispatcherInterface $eventDispatcher,
        ObjectRouterInterface $objectRouter,
    ): Response {
        if ($rideEstimate->getRide()?->getId() !== $ride->getId()) {
            throw $this->createNotFoundException();
        }

        $form = $this->createForm(RideEstimateEditType::class, $rideEstimate);

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->managerRegistry->getManager()->flush();

            $eventDispatcher->dispatch(new RideEstimateUpdatedEvent($rideEstimate), RideEstimateUpdatedEvent::NAME);

            return $this->redirect($objectRouter->generate($ride));
        }

        return $this->render('RideEstimate/edit.html.twig', [
            'form' => $form->createView(),
            'ride' => $ride,
            'rideEstimate' => $rideEstimate,
        ]);
    }

    #[IsGranted('delete', 'rideEstimate')]
    #[Route(
        '/{citySlug}/{rideIdentifier}/deleteestimate/{estimateId}',
        name: 'caldera_criticalmass_ride_deleteestimate',
        requirements: ['estimateId' => '\d+'],
        methods: ['POST'],
        priority: 60
    )]
    public function deleteAction(
        Request $request,
        #[MapEntity(id: 'estimateId')] RideEstimate $rideEstimate,
        Ride $ride,
        EventDispatcherInterface $eventDispatcher,
        ObjectRouterInterface $objectRouter,
    ): Response {
        if ($rideEstimate->getRide()?->getId() !== $ride->getId()) {
            throw $this->createNotFoundException();
        }

        if (!$this->isCsrfTokenValid('rideestimate_delete_' . $rideEstimate->getId(), $request->request->get('_token'))) {
            return $this->redirect($objectRouter->generate($ride));
        }

        $manager = $this->managerRegistry->getManager();
        $manager->remove($rideEstimate);
        $manager->flush();

        // Erst nach dem Flush neu rechnen, sonst zaehlt die geloeschte Schaetzung noch mit
        $eventDispatcher->dispatch(new RideEstimateDeletedEvent($rideEstimate), RideEstimateDeletedEvent::NAME);

        return $this->redirect($objectRouter->generate($ride));
    }

    /**
     * Vorlage fuer das Formular, bei einem Konto mit seiner bisherigen Zahl. Gespeichert
     * wird sie nur fuer Gaeste, siehe saveEstimate().
     */
    private function draftEstimate(RideEstimateRepository $rideEstimateRepository, Ride $ride, ?UserInterface $user): RideEstimate
    {
        $draft = (new RideEstimate())->setRide($ride);

        if ($user instanceof User) {
            $draft
                ->setUser($user)
                ->setEstimatedParticipants($rideEstimateRepository->findParticipantEstimateByUserAndRide($user, $ride)?->getEstimatedParticipants());
        }

        return $draft;
    }

    private function saveEstimate(RideEstimate $draft, Ride $ride, ParticipantEstimateWriter $estimateWriter, EventDispatcherInterface $eventDispatcher): void
    {
        $user = $draft->getUser();

        if ($user instanceof User) {
            $estimateWriter->write($user, $ride, static fn (RideEstimate $estimate): RideEstimate => $estimate
                ->setEstimatedParticipants($draft->getEstimatedParticipants())
                ->setDateTime(new \DateTime()));

            return;
        }

        $manager = $this->managerRegistry->getManager();
        $manager->persist($draft);
        $manager->flush();

        $eventDispatcher->dispatch(new RideEstimateCreatedEvent($draft), RideEstimateCreatedEvent::NAME);
    }
}
