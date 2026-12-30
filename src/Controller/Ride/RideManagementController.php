<?php declare(strict_types=1);

namespace App\Controller\Ride;

use App\Controller\AbstractController;
use App\Criticalmass\Moderation\LockedChange;
use App\Criticalmass\RateLimit\CreationLimit;
use App\Criticalmass\RateLimit\RideChangeLimit;
use App\Criticalmass\Router\ObjectRouterInterface;
use App\Criticalmass\Upload\Quota\ImageFormThrottle;
use App\Entity\City;
use App\Entity\Ride;
use App\Form\Type\RideDisableType;
use App\Form\Type\RideSocialPreviewType;
use App\Form\Type\RideType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Form\Form;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class RideManagementController extends AbstractController
{
    #[IsGranted('ROLE_USER')]
    #[Route('/{citySlug}/add-ride', name: 'caldera_criticalmass_ride_add', priority: 70)]
    public function addAction(Request $request, EntityManagerInterface $entityManager, City $city, ObjectRouterInterface $objectRouter, CreationLimit $creationLimit, ?UserInterface $user = null): Response
    {
        $ride = new Ride();
        $ride
            ->setCity($city)
            ->setUser($user)
            ->setDateTime(new \DateTime())
            ->setLatitude($city->getLatitude())
            ->setLongitude($city->getLongitude())
        ;

        $form = $this->createForm(RideType::class, $ride, [
            'action' => $objectRouter->generate($city,'caldera_criticalmass_ride_add'),
        ]);

        if ($request->isMethod(Request::METHOD_POST)) {
            return $this->addPostAction($request, $ride, $entityManager, $objectRouter, $city, $form, $creationLimit, $user);
        } else {
            return $this->addGetAction($request, $ride, $entityManager, $objectRouter, $city, $form, $user);
        }
    }

    protected function addGetAction(Request $request, Ride $ride, EntityManagerInterface $entityManager, ObjectRouterInterface $objectRouter, City $city, FormInterface $form, ?UserInterface $user = null): Response
    {
        return $this->render('RideManagement/edit.html.twig', [
            'ride' => $ride,
            'form' => $form->createView(),
            'city' => $city,
            'dateTime' => new \DateTime(),
        ]);
    }

    protected function addPostAction(
        Request $request,
        Ride $ride,
        EntityManagerInterface $entityManager,
        ObjectRouterInterface $objectRouter,
        City $city,
        FormInterface $form,
        CreationLimit $creationLimit,
        ?UserInterface $user = null
    ): Response {
        $form->handleRequest($request);

        $accepted = true;

        if ($form->isSubmitted() && $form->isValid() && $accepted = $creationLimit->accept($form, $ride)) {
            $ride = $form->getData();

            $entityManager->persist($ride);
            $entityManager->flush();

            /* As we have created our new ride, we serve the user the new "edit ride form". Normally it would be enough
            just to change the action url of the form, but we are far to stupid for this hack. */
            $form = $this->createForm(RideType::class, $ride, [
                'action' => $objectRouter->generate($ride, 'caldera_criticalmass_ride_edit'),
            ]);

            $request->getSession()->getFlashBag()->add('success', 'Deine Änderungen wurden gespeichert.');

            return $this->redirect($objectRouter->generate($ride));
        }

        return $this->render('RideManagement/edit.html.twig', [
            'ride' => $ride,
            'form' => $form->createView(),
            'city' => $city,
            'dateTime' => new \DateTime(),
        ], new Response(status: $accepted ? Response::HTTP_OK : Response::HTTP_TOO_MANY_REQUESTS));
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/{citySlug}/{rideIdentifier}/edit', name: 'caldera_criticalmass_ride_edit', priority: 70)]
    public function editAction(
        Request $request,
        Ride $ride,
        ObjectRouterInterface $objectRouter,
        LockedChange $lockedChange,
        RideChangeLimit $rideChangeLimit,
        ?UserInterface $user = null
    ): Response {
        // Das Feld zum Einschalten haengt vom Stand der Tour ab, das Formular entsteht deshalb erst dort.
        $createForm = fn (): FormInterface => $this->createForm(RideType::class, $ride, [
            'action' => $objectRouter->generate($ride, 'caldera_criticalmass_ride_edit'),
        ]);

        if ($request->isMethod(Request::METHOD_POST)) {
            return $lockedChange->apply(
                $ride,
                fn (): Response => $this->editPostAction($request, $ride, $ride->getCity(), $createForm(), $objectRouter, $rideChangeLimit, $user),
            );
        }

        return $this->editGetAction($request, $ride, $ride->getCity(), $createForm(), $objectRouter, $user);
    }

    protected function editGetAction(
        Request $request,
        Ride $ride,
        City $city,
        FormInterface $form,
        ObjectRouterInterface $objectRouter,
        ?UserInterface $user = null
    ): Response {
        return $this->render('RideManagement/edit.html.twig', [
            'ride' => $ride,
            'city' => $city,
            'form' => $form->createView(),
            'dateTime' => new \DateTime(),
        ]);
    }

    protected function editPostAction(
        Request $request,
        Ride $ride,
        City $city,
        FormInterface $form,
        ObjectRouterInterface $objectRouter,
        RideChangeLimit $rideChangeLimit,
        ?UserInterface $user = null
    ): Response {
        $form->handleRequest($request);
        $accepted = true;

        if ($form->isSubmitted() && $form->isValid() && $accepted = $rideChangeLimit->accept($form)) {
            $ride
                ->setUpdatedAt(new \DateTime())
                ->setUser($user);

            if ($ride->isEnabled()) {
                $ride->setDisabledReason(null)->setDisabledByModeration(false);
            }

            $this->managerRegistry->getManager()->flush();

            $request->getSession()->getFlashBag()->add('success', 'Deine Änderungen wurden gespeichert.');

            return $this->redirect($objectRouter->generate($ride));
        }

        return $this->render('RideManagement/edit.html.twig', [
            'ride' => $ride,
            'city' => $city,
            'form' => $form->createView(),
            'dateTime' => new \DateTime(),
        ], new Response(status: $accepted ? Response::HTTP_OK : Response::HTTP_TOO_MANY_REQUESTS));
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/{citySlug}/{rideIdentifier}/socialpreview', name: 'caldera_criticalmass_ride_socialpreview', priority: 70)]
    public function socialPreviewAction(
        EntityManagerInterface $entityManager,
        Request $request,
        ObjectRouterInterface $objectRouter,
        Ride $ride,
        ImageFormThrottle $imageFormThrottle,
        RideChangeLimit $rideChangeLimit,
        ?UserInterface $user = null
    ): Response {
        $form = $this->createForm(RideSocialPreviewType::class, $ride, [
            'action' => $objectRouter->generate($ride, 'caldera_criticalmass_ride_socialpreview'),
        ]);

        if ($request->isMethod(Request::METHOD_POST)) {
            return $this->socialPreviewPostAction($entityManager, $request, $ride, $form, $imageFormThrottle, $rideChangeLimit, $user);
        } else {
            return $this->socialPreviewGetAction($entityManager, $request, $ride, $form, $user);
        }
    }

    protected function socialPreviewGetAction(
        EntityManagerInterface $entityManager,
        Request $request,
        Ride $ride,
        Form $form,
        ?UserInterface $user = null
    ): Response {
        return $this->render('RideManagement/social_preview.html.twig', [
            'ride' => $ride,
            'form' => $form->createView(),
        ]);
    }

    protected function socialPreviewPostAction(
        EntityManagerInterface $entityManager,
        Request $request,
        Ride $ride,
        Form $form,
        ImageFormThrottle $imageFormThrottle,
        RideChangeLimit $rideChangeLimit,
        ?UserInterface $user = null
    ): Response {
        $form->handleRequest($request);
        $accepted = $imageFormThrottle->accept($form, $user);

        if ($form->isSubmitted() && $form->isValid() && $accepted = $rideChangeLimit->accept($form)) {
            $ride
                ->setUpdatedAt(new \DateTime())
                ->setUser($user);

            $entityManager->flush();

            $request->getSession()->getFlashBag()->add('success', 'Änderungen gespeichert!');
        }

        $response = $this->socialPreviewGetAction($entityManager, $request, $ride, $form, $user);

        if (!$accepted) {
            $response->setStatusCode(Response::HTTP_TOO_MANY_REQUESTS);
        }

        return $response;
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/{citySlug}/{rideIdentifier}/disable', name: 'caldera_criticalmass_ride_disable', priority: 70)]
    public function disableAction(Request $request, ManagerRegistry $registry, Ride $ride, ObjectRouterInterface $objectRouter, LockedChange $lockedChange, RideChangeLimit $rideChangeLimit, ?UserInterface $user = null): RedirectResponse
    {
        if ($request->isMethod(Request::METHOD_POST)) {
            $lockedChange->apply($ride, function () use ($request, $registry, $ride, $rideChangeLimit): void {
                // Was die Administration abgesagt hat, behaelt auch ihren Grund.
                if (!$this->isGranted('enable', $ride)) {
                    return;
                }

                $disableForm = $this->createForm(RideDisableType::class, $ride);
                $disableForm->handleRequest($request);

                if (!$disableForm->isSubmitted() || !$disableForm->isValid()) {
                    return;
                }

                if (!$rideChangeLimit->isAccepted()) {
                    $this->addFlash('danger', RideChangeLimit::MESSAGE);

                    return;
                }

                $ride->setEnabled(false);

                if ($this->isGranted('ROLE_ADMIN')) {
                    $ride->setDisabledByModeration(true);
                }

                $registry->getManager()->flush();
            });
        }

        return $this->redirect($objectRouter->generate($ride));
    }

    #[IsGranted('ROLE_USER')]
    #[IsGranted('enable', 'ride')]
    #[Route('/{citySlug}/{rideIdentifier}/enable', name: 'caldera_criticalmass_ride_enable', methods: ['POST'], priority: 70)]
    public function enableAction(Request $request, ManagerRegistry $registry, Ride $ride, ObjectRouterInterface $objectRouter, LockedChange $lockedChange, RideChangeLimit $rideChangeLimit, ?UserInterface $user = null): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('ride_enable_' . $ride->getId(), $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $lockedChange->apply($ride, function () use ($registry, $ride, $rideChangeLimit): void {
            $this->denyAccessUnlessGranted('enable', $ride);

            if (!$rideChangeLimit->isAccepted()) {
                $this->addFlash('danger', RideChangeLimit::MESSAGE);

                return;
            }

            $ride->setEnabled(true)
                ->setDisabledByModeration(false)
                ->setDisabledReason(null)
                ->setDisabledReasonMessage(null);

            $registry->getManager()->flush();
        });

        return $this->redirect($objectRouter->generate($ride));
    }
}
