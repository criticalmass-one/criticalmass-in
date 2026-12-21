<?php declare(strict_types=1);

namespace App\Controller\Ride;

use App\Criticalmass\Util\ClientIpKey;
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
        ?UserInterface $user = null
    ): Response {
        [$rideEstimate, $isUpdate] = $this->findOrCreateEstimate($rideEstimateRepository, $ride, $user);

        $estimateForm = $this->createForm(RideEstimateType::class, $rideEstimate, [
            'action' => $objectRouter->generate($ride, 'caldera_criticalmass_ride_addestimate')
        ]);

        $estimateForm->handleRequest($request);

        if ($estimateForm->isSubmitted() && $estimateForm->isValid()) {
            $manager = $this->managerRegistry->getManager();
            $manager->persist($estimateForm->getData());
            $manager->flush();

            $this->dispatchEstimateEvent($eventDispatcher, $rideEstimate, $isUpdate);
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
        ?UserInterface $user = null
    ): Response {
        [$rideEstimate, $isUpdate] = $this->findOrCreateEstimate($rideEstimateRepository, $ride, $this->getUser());

        $estimateForm = $this->createForm(RideEstimateType::class, $rideEstimate, [
            'action' => $objectRouter->generate($ride, 'caldera_criticalmass_ride_addestimate_anonymous')
        ]);

        $estimateForm->handleRequest($request);

        if ($estimateForm->isSubmitted() && $estimateForm->isValid()) {
            // Jede Gast-Abgabe ist eine eigene Zeile im Mittelwert der Tour (F12).
            // Angemeldete Konten haben je Tour nur eine Schaetzung und brauchen das nicht.
            if (!$this->getUser() instanceof User) {
                $ip = ClientIpKey::fromRequest($request);
                $hourly = $rideEstimateGuestLimiter->create('ip-' . $ip);

                // Erst nachsehen, ob der Stundeneimer noch etwas hergibt, und nur dann
                // die Marke der Tour verbrauchen — sonst kostete eine abgelehnte Abgabe
                // die Tagesmarke, ohne dass etwas gespeichert wurde.
                if ($hourly->consume(0)->getRemainingTokens() < 1) {
                    $this->addFlash('danger', 'Von hier aus wurden in der letzten Stunde schon viele Schätzungen abgegeben. Bitte versuche es später noch einmal.');

                    return $this->redirect($objectRouter->generate($ride));
                }

                if (!$rideEstimateGuestRideLimiter->create(sprintf('ip-%s-ride-%d', $ip, $ride->getId()))->consume()->isAccepted()) {
                    $this->addFlash('danger', 'Von hier aus wurden für diese Tour heute schon Schätzungen abgegeben. Bitte versuche es morgen noch einmal.');

                    return $this->redirect($objectRouter->generate($ride));
                }

                $hourly->consume();
            }

            $manager = $this->managerRegistry->getManager();
            $manager->persist($estimateForm->getData());
            $manager->flush();

            $this->dispatchEstimateEvent($eventDispatcher, $rideEstimate, $isUpdate);

            return $this->redirect($objectRouter->generate($ride));
        }

        return $this->render('RideEstimate/anonymous.html.twig', [
            'estimateForm' => $estimateForm->createView(),
            'ride' => $ride,
        ]);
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
     * Ein angemeldeter Benutzer hat je Tour hoechstens eine Teilnehmerschaetzung:
     * eine erneute Abgabe aktualisiert sie, statt den Durchschnitt mit einer
     * weiteren Zeile zu verzerren.
     *
     * @return array{0: RideEstimate, 1: bool}
     */
    private function findOrCreateEstimate(RideEstimateRepository $rideEstimateRepository, Ride $ride, ?UserInterface $user): array
    {
        if ($user instanceof User) {
            $rideEstimate = $rideEstimateRepository->findParticipantEstimateByUserAndRide($user, $ride);

            if ($rideEstimate) {
                $rideEstimate->setDateTime(new \DateTime());

                return [$rideEstimate, true];
            }
        }

        $rideEstimate = new RideEstimate();
        $rideEstimate
            ->setUser($user instanceof User ? $user : null)
            ->setRide($ride);

        return [$rideEstimate, false];
    }

    private function dispatchEstimateEvent(EventDispatcherInterface $eventDispatcher, RideEstimate $rideEstimate, bool $isUpdate): void
    {
        if ($isUpdate) {
            $eventDispatcher->dispatch(new RideEstimateUpdatedEvent($rideEstimate), RideEstimateUpdatedEvent::NAME);
        } else {
            $eventDispatcher->dispatch(new RideEstimateCreatedEvent($rideEstimate), RideEstimateCreatedEvent::NAME);
        }
    }
}
