<?php declare(strict_types=1);

namespace App\Controller\City;

use App\Controller\AbstractController;
use App\Criticalmass\City\CityCreator;
use App\Criticalmass\City\CitySlugException;
use App\Criticalmass\City\NewCityCheck;
use App\Criticalmass\OpenStreetMap\NominatimCityBridge\NominatimCityBridge;
use App\Criticalmass\RateLimit\CreationLimit;
use App\Criticalmass\Router\ObjectRouterInterface;
use App\Criticalmass\Upload\Quota\ImageFormThrottle;
use App\Entity\City;
use App\Entity\Region;
use App\Event\City\CityCreatedEvent;
use App\Event\City\CityUpdatedEvent;
use App\Factory\City\CityFactoryInterface;
use App\Form\Type\CityType;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class CityManagementController extends AbstractController
{
    #[IsGranted('ROLE_USER')]
    // Vorrang vor den Regionsseiten (140), die "addcity" sonst fuer eine Region hielten.
    #[Route('/world/{slug1}/addcity', name: 'caldera_criticalmass_city_add_region_1', priority: 150)]
    #[Route('/world/{slug1}/{slug2}/addcity', name: 'caldera_criticalmass_city_add_region_2', priority: 150)]
    #[Route('/world/{slug1}/{slug2}/{slug3}/addcity', name: 'caldera_criticalmass_city_add', priority: 95)]
    #[Route('/{citySlug}/add', name: 'caldera_criticalmass_city_add_slug', priority: 95)]
    public function addAction(
        Request $request,
        NewCityCheck $newCityCheck,
        NominatimCityBridge $nominatimCityBridge,
        EventDispatcherInterface $eventDispatcher,
        ObjectRouterInterface $objectRouter,
        CityFactoryInterface $cityFactory,
        ImageFormThrottle $imageFormThrottle,
        CityCreator $cityCreator,
        CreationLimit $creationLimit,
        ?UserInterface $user = null,
        ?string $slug1 = null,
        ?string $slug2 = null,
        ?string $slug3 = null,
        ?string $citySlug = null
    ): Response {
        $city = null;
        $region = null;

        if (null !== $citySlug) {
            // Beim Absenden steht alles im Formular, Nominatim wird nicht noch einmal gefragt.
            if (!$request->isMethod(Request::METHOD_POST)) {
                $city = $nominatimCityBridge->lookupCity($citySlug)
                    ?? throw $this->createNotFoundException('City not found');
                $region = $city->getRegion();
            }
        } else {
            $region = match (true) {
                null !== $slug3 => $newCityCheck->findRegion($slug3, $slug2),
                null !== $slug2 => $newCityCheck->findRegion($slug2, $slug1),
                default => $newCityCheck->findRegion((string) $slug1),
            } ?? throw $this->createNotFoundException('Region not found');
        }

        if (null === $city) {
            $cityFactory->withUser($user);

            if (null !== $region) {
                $cityFactory->withRegion($region);
            }

            $city = $cityFactory->build();
        }

        $form = $this->createForm(CityType::class, $city, [
            'action' => null === $region
                ? $this->generateUrl('caldera_criticalmass_city_add_slug', ['citySlug' => $citySlug])
                : $objectRouter->generate($region, 'caldera_criticalmass_city_add'),
        ]);

        if (Request::METHOD_POST == $request->getMethod()) {
            return $this->addPostAction($request, $eventDispatcher, $objectRouter, $city, $region, $form, $imageFormThrottle, $cityCreator, $creationLimit, $user);
        }

        return $this->addGetAction($request, $eventDispatcher, $objectRouter, $city, $region, $form, $user);
    }

    protected function addGetAction(
        Request $request,
        EventDispatcherInterface $eventDispatcher,
        ObjectRouterInterface $objectRouter,
        City $city,
        ?Region $region,
        FormInterface $form,
        ?UserInterface $user = null
    ): Response {
        return $this->render('CityManagement/edit.html.twig', [
            'city' => $city,
            'form' => $form->createView(),
            'country' => $region?->getParent()?->getName(),
            'state' => $region?->getName(),
            'region' => $region,
        ]);
    }

    protected function addPostAction(
        Request $request,
        EventDispatcherInterface $eventDispatcher,
        ObjectRouterInterface $objectRouter,
        City $city,
        ?Region $region,
        FormInterface $form,
        ImageFormThrottle $imageFormThrottle,
        CityCreator $cityCreator,
        CreationLimit $creationLimit,
        ?UserInterface $user = null
    ): Response {
        $form->handleRequest($request);
        $accepted = $imageFormThrottle->accept($form, $user);

        if ($form->isSubmitted() && $form->isValid() && $accepted = $creationLimit->accept($form, $city)) {
            try {
                $cityCreator->create($city);
                $eventDispatcher->dispatch(new CityCreatedEvent($city), CityCreatedEvent::NAME);

                $request->getSession()->getFlashBag()->add('success', 'Deine Änderungen wurden gespeichert.');

                return $this->redirect($objectRouter->generate($city));
            } catch (CitySlugException $exception) {
                $form->get('city')->addError(new FormError($exception->getMessage()));
            }
        }

        $response = $this->render('CityManagement/edit.html.twig', [
            'city' => $city,
            'form' => $form->createView(),
            'country' => $region?->getParent()?->getName(),
            'state' => $region?->getName(),
            'region' => $region,
        ]);

        if (!$accepted) {
            $response->setStatusCode(Response::HTTP_TOO_MANY_REQUESTS);
        }

        return $response;
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/{citySlug}/edit', name: 'caldera_criticalmass_city_edit', priority: 95)]
    public function editAction(
        Request $request,
        EventDispatcherInterface $eventDispatcher,
        City $city,
        ObjectRouterInterface $objectRouter,
        ImageFormThrottle $imageFormThrottle,
        ?UserInterface $user = null
    ): Response {
        $form = $this->createForm(CityType::class, $city, [
            'action' => $objectRouter->generate($city, 'caldera_criticalmass_city_edit'),
        ]);

        if (Request::METHOD_POST === $request->getMethod()) {
            return $this->editPostAction($request, $eventDispatcher, $city, $form, $objectRouter, $imageFormThrottle, $user);
        }

        return $this->editGetAction($request, $eventDispatcher, $city, $form, $objectRouter, $user);
    }

    protected function editGetAction(
        Request $request,
        EventDispatcherInterface $eventDispatcher,
        City $city,
        FormInterface $form,
        ObjectRouterInterface $objectRouter,
        ?UserInterface $user = null
    ): Response {
        return $this->render('CityManagement/edit.html.twig', [
            'city' => $city,
            'form' => $form->createView(),
            'country' => $city->getRegion()->getParent()->getName(),
            'state' => $city->getRegion()->getName(),
            'region' => $city->getRegion(),
        ]);
    }

    protected function editPostAction(
        Request $request,
        EventDispatcherInterface $eventDispatcher,
        City $city,
        FormInterface $form,
        ObjectRouterInterface $objectRouter,
        ImageFormThrottle $imageFormThrottle,
        ?UserInterface $user = null
    ): Response {
        $form->handleRequest($request);
        $accepted = $imageFormThrottle->accept($form, $user);

        if ($form->isSubmitted() && $form->isValid()) {
            $city
                ->setUpdatedAt(new \DateTime())
                ->setUser($user);

            $this->managerRegistry->getManager()->flush();

            $eventDispatcher->dispatch(new CityUpdatedEvent($city), CityUpdatedEvent::NAME);

            $request->getSession()->getFlashBag()->add('success', 'Deine Änderungen wurden gespeichert.');

            return $this->redirect($objectRouter->generate($city));
        }

        $response = $this->render('CityManagement/edit.html.twig', [
            'city' => $city,
            'form' => $form->createView(),
            'country' => $city->getRegion()->getParent()->getName(),
            'state' => $city->getRegion()->getName(),
            'region' => $city->getRegion(),
        ]);

        if (!$accepted) {
            $response->setStatusCode(Response::HTTP_TOO_MANY_REQUESTS);
        }

        return $response;
    }
}
