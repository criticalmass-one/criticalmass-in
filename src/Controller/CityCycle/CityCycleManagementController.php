<?php declare(strict_types=1);

namespace App\Controller\CityCycle;

use App\Controller\AbstractController;
use App\Criticalmass\Moderation\LockedChange;
use App\Criticalmass\RateLimit\CreationLimit;
use App\Criticalmass\Router\ObjectRouterInterface;
use App\Entity\City;
use App\Entity\CityCycle;
use App\Form\Type\CityCycleType;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class CityCycleManagementController extends AbstractController
{
    #[IsGranted('ROLE_USER')]
    #[Route('/{citySlug}/cycles/add', name: 'caldera_criticalmass_citycycle_add', priority: 80)]
    public function addAction(Request $request, City $city, ObjectRouterInterface $objectRouter, CreationLimit $creationLimit, ?UserInterface $user = null): Response
    {
        $cityCycle = new CityCycle();
        $cityCycle
            ->setCity($city)
            ->setUser($user);

        $form = $this->createForm(CityCycleType::class, $cityCycle, [
            'action' => $objectRouter->generate($city, 'caldera_criticalmass_citycycle_add'),
        ]);

        if (Request::METHOD_POST === $request->getMethod()) {
            return $this->addPostAction($request, $cityCycle, $form, $objectRouter, $creationLimit);
        } else {
            return $this->addGetAction($request, $cityCycle, $form, $objectRouter);
        }
    }

    protected function addGetAction(Request $request, CityCycle $cityCycle, FormInterface $form, ObjectRouterInterface $objectRouter): Response
    {
        return $this->render('CityCycle/edit.html.twig', [
            'city' => $cityCycle->getCity(),
            'cityCycle' => $cityCycle,
            'form' => $form->createView(),
        ]);
    }

    protected function addPostAction(Request $request, CityCycle $cityCycle, FormInterface $form, ObjectRouterInterface $objectRouter, CreationLimit $creationLimit): Response
    {
        $city = $cityCycle->getCity();

        $form->handleRequest($request);

        $accepted = true;

        if ($form->isSubmitted() && $form->isValid() && $accepted = $creationLimit->accept($form, $cityCycle)) {
            $em = $this->managerRegistry->getManager();
            $em->persist($cityCycle);
            $em->flush();

            $request->getSession()->getFlashBag()->add('success', 'Deine Änderungen wurden gespeichert.');

            return $this->redirect($objectRouter->generate($city, 'caldera_criticalmass_citycycle_list'));
        }

        return $this->render('CityCycle/edit.html.twig', [
            'city' => $city,
            'cityCycle' => $cityCycle,
            'form' => $form->createView(),
        ], new Response(status: $accepted ? Response::HTTP_OK : Response::HTTP_TOO_MANY_REQUESTS));
    }

    #[IsGranted('ROLE_USER')]
    #[IsGranted('edit', 'cityCycle')]
    #[Route('/{citySlug}/cycles/{id}/edit', requirements: ['id' => '\d+'], name: 'caldera_criticalmass_citycycle_edit', priority: 80)]
    public function editAction(
        Request $request,
        CityCycle $cityCycle,
        ObjectRouterInterface $objectRouter,
        LockedChange $lockedChange,
        ?UserInterface $user = null
    ): Response {
        $edit = function (bool $submitted) use ($request, $cityCycle, $objectRouter, $user): Response {
            $this->denyAccessUnlessGranted('edit', $cityCycle);
            $cityCycle->setUser($user);

            $form = $this->createForm(CityCycleType::class, $cityCycle, [
                'action' => $objectRouter->generate($cityCycle, 'caldera_criticalmass_citycycle_edit'),
            ]);

            return $submitted
                ? $this->editPostAction($request, $cityCycle, $form, $objectRouter, $user)
                : $this->editGetAction($request, $cityCycle, $form, $objectRouter, $user);
        };

        return $request->isMethod(Request::METHOD_POST)
            ? $lockedChange->apply($cityCycle, static fn (): Response => $edit(true))
            : $edit(false);
    }

    protected function editGetAction(Request $request, CityCycle $cityCycle, FormInterface $form, ObjectRouterInterface $objectRouter, ?UserInterface $user = null): Response
    {
        return $this->render('CityCycle/edit.html.twig', [
            'city' => $cityCycle->getCity(),
            'cityCycle' => $cityCycle,
            'form' => $form->createView(),
        ]);
    }

    protected function editPostAction(Request $request, CityCycle $cityCycle, FormInterface $form, ObjectRouterInterface $objectRouter, ?UserInterface $user = null): Response
    {
        $city = $cityCycle->getCity();

        $previousValidUntil = $cityCycle->getValidUntil();

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if ($this->isGranted('ROLE_ADMIN')) {
                $cityCycle->recordModeration($previousValidUntil);
            }

            $em = $this->managerRegistry->getManager();
            $em->persist($cityCycle);
            $em->flush();

            $form = $this->createForm(CityCycleType::class, $cityCycle, [
                'action' => $objectRouter->generate($cityCycle, 'caldera_criticalmass_citycycle_edit'),
            ]);

            $request->getSession()->getFlashBag()->add('success', 'Deine Änderungen wurden gespeichert.');
        }

        return $this->render('CityCycle/edit.html.twig', [
            'city' => $city,
            'cityCycle' => $cityCycle,
            'form' => $form->createView(),
        ]);
    }

    #[IsGranted('ROLE_USER')]
    #[IsGranted('disable', 'cityCycle')]
    #[Route('/{citySlug}/cycles/{id}/disable', requirements: ['id' => '\d+'], name: 'caldera_criticalmass_citycycle_disable', methods: ['POST'], priority: 80)]
    public function disableAction(
        Request $request,
        CityCycle $cityCycle,
        ManagerRegistry $managerRegistry,
        ObjectRouterInterface $objectRouter,
        LockedChange $lockedChange,
    ): Response {
        if (!$this->isCsrfTokenValid('citycycle_disable_' . $cityCycle->getId(), $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $lockedChange->apply($cityCycle, function () use ($cityCycle, $managerRegistry): void {
            $this->denyAccessUnlessGranted('disable', $cityCycle);
            $cityCycle->retire();

            if ($this->isGranted('ROLE_ADMIN')) {
                $cityCycle->setDisabledByModeration(true);
            }

            $managerRegistry->getManager()->flush();
        });

        return $this->redirect($objectRouter->generate($cityCycle->getCity(), 'caldera_criticalmass_citycycle_list'));
    }
}
