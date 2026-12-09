<?php declare(strict_types=1);

namespace App\Controller\Ride;

use App\Criticalmass\Router\ObjectRouterInterface;
use App\Event\RideEstimate\RideEstimateCreatedEvent;
use App\Event\RideEstimate\RideEstimateUpdatedEvent;
use App\Controller\AbstractController;
use App\Entity\Ride;
use App\Entity\RideEstimate;
use App\Entity\User;
use App\Form\Type\RideEstimateType;
use App\Repository\RideEstimateRepository;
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
        ?UserInterface $user = null
    ): Response {
        [$rideEstimate, $isUpdate] = $this->findOrCreateEstimate($rideEstimateRepository, $ride, $this->getUser());

        $estimateForm = $this->createForm(RideEstimateType::class, $rideEstimate, [
            'action' => $objectRouter->generate($ride, 'caldera_criticalmass_ride_addestimate_anonymous')
        ]);

        $estimateForm->handleRequest($request);

        if ($estimateForm->isSubmitted() && $estimateForm->isValid()) {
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
