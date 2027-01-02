<?php declare(strict_types=1);

namespace App\Controller\Ride;

use App\Criticalmass\RateLimit\CreationLimit;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use App\Criticalmass\Router\ObjectRouterInterface;
use App\Entity\Ride;
use App\Repository\RideRepository;
use App\Controller\AbstractController;
use App\Entity\Subride;
use App\Form\Type\SubrideType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class SubrideController extends AbstractController
{
    #[IsGranted('ROLE_USER')]
    #[Route(
        '/{citySlug}/{rideIdentifier}/addsubride',
        name: 'caldera_criticalmass_subride_add',
        priority: 20
    )]
    public function addAction(Request $request, Ride $ride, UserInterface $user, ObjectRouterInterface $objectRouter, CreationLimit $creationLimit): Response
    {
        $subride = new Subride();
        $subride
            ->setDateTime($this->localWallTime($ride))
            ->setRide($ride)
            ->setUser($user);

        $form = $this->createForm(SubrideType::class, $subride, [
            'action' => $objectRouter->generate($ride, 'caldera_criticalmass_subride_add'),
        ]);

        if (Request::METHOD_POST === $request->getMethod()) {
            return $this->addPostAction($request, $subride, $form, $objectRouter, $creationLimit);
        } else {
            return $this->addGetAction($request, $subride, $form, $objectRouter);
        }
    }

    protected function addGetAction(Request $request, Subride $subride, FormInterface $form, ObjectRouterInterface $objectRouter): Response
    {
        return $this->render('Subride/edit.html.twig', [
            'subride' => null,
            'form' => $form->createView(),
            'city' => $subride->getRide()->getCity(),
            'ride' => $subride->getRide(),
        ]);
    }

    protected function addPostAction(Request $request, Subride $subride, FormInterface $form, ObjectRouterInterface $objectRouter, CreationLimit $creationLimit): Response
    {
        $form->handleRequest($request);
        $accepted = true;

        if ($form->isSubmitted() && $form->isValid() && $accepted = $creationLimit->accept($form, $subride)) {
            $em = $this->managerRegistry->getManager();
            $em->persist($subride);
            $em->flush();

            /* As we have created our new ride, we serve the user the new "edit ride form". Normally it would be enough
            just to change the action url of the form, but we are far to stupid for this hack. */
            $form = $this->createForm(SubrideType::class, $subride, [
                'action' => $objectRouter->generate($subride, 'caldera_criticalmass_subride_edit'),
            ]);
        }

        // QND: this is a try to serve an instance of the new created subride to get the marker to the right place
        return $this->render('Subride/edit.html.twig', [
            'subride' => $subride,
            'form' => $form->createView(),
            'city' => $subride->getRide()->getCity(),
            'ride' => $subride->getRide(),
        ], new Response(status: $accepted ? Response::HTTP_OK : Response::HTTP_TOO_MANY_REQUESTS));
    }

    #[IsGranted('ROLE_USER')]
    #[Route(
        '/{citySlug}/{rideIdentifier}/editsubride/{id}',
        requirements: ['id' => '\d+'],
        name: 'caldera_criticalmass_subride_edit',
        priority: 20
    )]
    public function editAction(Request $request, #[MapEntity(disabled: true)] Ride $ride, Subride $subride, ObjectRouterInterface $objectRouter): Response
    {
        if ($subride->getRide() !== $ride) {
            throw $this->createNotFoundException('Subride not found');
        }

        $form = $this->createForm(SubrideType::class, $subride, [
            'action' => $objectRouter->generate($subride, 'caldera_criticalmass_subride_edit'),
        ]);

        if (Request::METHOD_POST === $request->getMethod()) {
            return $this->editPostAction($request, $subride, $form);
        } else {
            return $this->editGetAction($request, $subride, $form);
        }
    }

    protected function editGetAction(Request $request, Subride $subride, FormInterface $form): Response
    {
        return $this->render('Subride/edit.html.twig', [
            'subride' => null,
            'form' => $form->createView(),
            'city' => $subride->getRide()->getCity(),
            'ride' => $subride->getRide(),
        ]);
    }

    protected function editPostAction(Request $request, Subride $subride, FormInterface $form): Response
    {
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $em = $this->managerRegistry->getManager();
            $em->flush();

            $request->getSession()->getFlashBag()->add('success', 'Deine Änderungen wurden gespeichert.');
        }

        return $this->render('Subride/edit.html.twig', [
            'ride' => $subride->getRide(),
            'city' => $subride->getRide()->getCity(),
            'subride' => $subride,
            'form' => $form->createView(),
            'dateTime' => new \DateTime(),
        ]);
    }

    #[IsGranted('ROLE_USER')]
    #[Route(
        '/{citySlug}/{rideIdentifier}/preparecopysubrides',
        name: 'caldera_criticalmass_subride_preparecopy',
        priority: 20
    )]
    public function preparecopyAction(
        RideRepository $rideRepository,
        Ride $ride
    ): Response {
        $oldRide = $rideRepository->getPreviousRideWithSubrides($ride);

        return $this->render('Subride/preparecopy.html.twig', [
            'oldRide' => $oldRide,
            'newRide' => $ride,
        ]);
    }

    #[IsGranted('ROLE_USER')]
    #[Route(
        '/{citySlug}/{rideIdentifier}/copysubrides/{newDate}',
        name: 'caldera_criticalmass_subride_copy',
        methods: ['POST'],
        priority: 20
    )]
    public function copyAction(
        Request $request,
        Ride $ride,
        string $newDate,
        ObjectRouterInterface $objectRouter,
        RideRepository $rideRepository,
        CreationLimit $creationLimit,
    ): Response {
        if (!$this->isCsrfTokenValid('subride_copy_' . $ride->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $newDateObj = \DateTime::createFromFormat('Y-m-d', $newDate);

        if (!$newDateObj) {
            throw $this->createNotFoundException('Invalid date format. Expected Y-m-d');
        }

        // Der RideValueResolver loest nur ein Argument namens $ride auf: Das ist die Tour, von der kopiert wird.
        $newRide = $rideRepository->findCityRideByDate($ride->getCity(), $newDateObj);

        if (!$newRide) {
            throw $this->createNotFoundException('Ride not found');
        }

        // Kopieren wird nur angeboten, solange die Zieltour keine Mini-Masses hat; ein zweiter Aufruf kopiert nichts.
        if ($newRide->getSubrides()->count() > 0) {
            return $this->redirect($objectRouter->generate($newRide, 'caldera_criticalmass_ride_show'));
        }

        if ($ride->getSubrides()->count() > 0) {
            $creationLimit->denyIfExhausted(new Subride(), $ride->getSubrides()->count());
        }

        $em = $this->managerRegistry->getManager();

        /** @var Subride $oldSubride */
        foreach ($ride->getSubrides() as $oldSubride) {
            $newSubride = clone $oldSubride;
            $newSubride->setUser($this->getUser());
            $newSubride->setRide($newRide);

            $newSubrideDateTime = new \DateTime($this->localWallTime($newRide)->format('Y-m-d') . ' ' . $oldSubride->getDateTime()->format('H:i:s'));
            $newSubride->setDateTime($newSubrideDateTime);

            $em->persist($newSubride);
        }

        $em->flush();

        return $this->redirect($objectRouter->generate($newRide, 'caldera_criticalmass_ride_show'));
    }

    /**
     * Mini-Masses speichern die Ortszeit der Stadt ohne Umrechnung, Touren dagegen UTC.
     */
    private function localWallTime(Ride $ride): \DateTime
    {
        $local = (clone ($ride->getDateTime() ?? new \DateTime()))->setTimezone(new \DateTimeZone($ride->getCity()->getTimezone() ?? 'Europe/Berlin'));

        return new \DateTime($local->format('Y-m-d H:i:s'));
    }
}
