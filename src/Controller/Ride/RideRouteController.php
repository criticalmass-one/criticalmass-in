<?php declare(strict_types=1);

namespace App\Controller\Ride;

use App\Controller\AbstractController;
use App\Criticalmass\PlannedRoute\PlannedRouteImporter;
use App\Criticalmass\RideRoute\RideRouteException;
use App\Criticalmass\RideRoute\RideRouteGpx;
use App\Criticalmass\RideRoute\RideRouteManager;
use App\Criticalmass\Router\ObjectRouterInterface;
use App\Entity\PlannedRoute;
use App\Entity\Ride;
use App\Entity\User;
use App\Form\Type\RideRouteRemoveType;
use App\Form\Type\RideRouteType;
use App\Repository\BlockedCityRepository;
use App\Repository\RideRouteRepository;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Der Routenverlauf einer Tour: setzen, ersetzen, entfernen und als GPX herunterladen.
 *
 * Setzen darf jedes angemeldete Konto, wie das Bearbeiten der Tour — es ist ein Wiki.
 * Wer einen Verlauf gesetzt und wer ihn abgelöst oder entfernt hat, wird gespeichert und
 * nirgends angezeigt.
 *
 * Priorität 70 wie `/edit` und `/profil`: über der Tourseite (-100) und unter allem,
 * was einen festen zweiten Abschnitt hat. Bei gesperrter Stadt gibt es die Seiten nicht.
 */
class RideRouteController extends AbstractController
{
    #[IsGranted('ROLE_USER')]
    #[Route('/{citySlug}/{rideIdentifier}/routenverlauf', name: 'caldera_criticalmass_ride_route', methods: ['GET', 'POST'], priority: 70)]
    public function editAction(
        Request $request,
        Ride $ride,
        #[CurrentUser] User $user,
        BlockedCityRepository $blockedCityRepository,
        RideRouteRepository $rideRouteRepository,
        RideRouteManager $rideRouteManager,
        ObjectRouterInterface $objectRouter,
        FormFactoryInterface $formFactory,
        #[Target] RateLimiterFactoryInterface $uploadLimiter,
        #[Target] RateLimiterFactoryInterface $trackEditLimiter,
        #[Target] RateLimiterFactoryInterface $rideRouteChangeLimiter,
    ): Response {
        $this->denyBlockedCity($ride, $blockedCityRepository);

        $form = $this->createForm(RideRouteType::class, null, [
            'action' => $objectRouter->generate($ride, 'caldera_criticalmass_ride_route'),
            // Die Auswahl eigener privater Routen gibt es nur, wo es private Routen gibt.
            'planned_route_owner' => $this->isGranted('ROLE_ACTIVITIES') ? $user : null,
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->throttleChange($trackEditLimiter, $rideRouteChangeLimiter);

            $file = $form->get('file')->getData();
            $plannedRoute = $form->has('plannedRoute') ? $form->get('plannedRoute')->getData() : null;

            try {
                if ($plannedRoute instanceof PlannedRoute) {
                    $rideRouteManager->setFromPlannedRoute($ride, $user, $plannedRoute);
                } else {
                    $this->throttle($uploadLimiter);

                    // Ein Upload jenseits von upload_max_filesize kommt ohne temporäre Datei an.
                    if (!$file instanceof UploadedFile || !$file->isValid()) {
                        throw new RideRouteException(PlannedRouteImporter::MESSAGE_NOT_GPX);
                    }

                    $rideRouteManager->setFromFile($ride, $user, $file->getPathname(), $file->getClientOriginalName());
                }

                $this->addFlash('success', 'Der Routenverlauf ist gespeichert.');

                return $this->keepPrivate($this->redirect($objectRouter->generate($ride)));
            } catch (RideRouteException $exception) {
                $form->get($plannedRoute instanceof PlannedRoute ? 'plannedRoute' : 'file')->addError(new FormError($exception->getMessage()));
            }
        }

        $rideRoute = $rideRouteRepository->findActiveForRide($ride);

        // Privat, weil die Seite mit ROLE_ACTIVITIES die Namen der eigenen Routen zeigt.
        return $this->keepPrivate($this->render('RideRoute/edit.html.twig', [
            'ride' => $ride,
            'city' => $ride->getCity(),
            'rideRoute' => $rideRoute,
            'form' => $form,
            'removeForm' => null !== $rideRoute ? $this->removeForm($formFactory, $objectRouter, $ride)->createView() : null,
        ]));
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/{citySlug}/{rideIdentifier}/routenverlauf/entfernen', name: 'caldera_criticalmass_ride_route_remove', methods: ['POST'], priority: 70)]
    public function removeAction(
        Request $request,
        Ride $ride,
        #[CurrentUser] User $user,
        BlockedCityRepository $blockedCityRepository,
        RideRouteManager $rideRouteManager,
        ObjectRouterInterface $objectRouter,
        FormFactoryInterface $formFactory,
        #[Target] RateLimiterFactoryInterface $trackEditLimiter,
        #[Target] RateLimiterFactoryInterface $rideRouteChangeLimiter,
    ): Response {
        $this->denyBlockedCity($ride, $blockedCityRepository);

        // Ausdrücklich abgesendet: Ein Formular ohne Namensraum gilt handleRequest() nur als
        // abgeschickt, wenn der Knopf mitreist — das Token allein soll aber genügen.
        $form = $this->removeForm($formFactory, $objectRouter, $ride);
        $form->submit($request->request->all());

        if (!$form->isValid()) {
            $this->addFlash('danger', 'Das Formular war abgelaufen. Bitte noch einmal versuchen.');

            return $this->keepPrivate($this->redirect($objectRouter->generate($ride, 'caldera_criticalmass_ride_route')));
        }

        $this->throttleChange($trackEditLimiter, $rideRouteChangeLimiter);

        if ($rideRouteManager->remove($ride, $user)) {
            $this->addFlash('success', 'Der Routenverlauf ist entfernt.');
        }

        return $this->keepPrivate($this->redirect($objectRouter->generate($ride)));
    }

    /**
     * Öffentlich wie die Tourseite, und nur so weit wie sie: Bei abgesagter Tour und bei
     * gesperrter Stadt gibt es keine Datei.
     */
    #[Route('/{citySlug}/{rideIdentifier}/routenverlauf/gpx', name: 'caldera_criticalmass_ride_route_gpx', methods: ['GET'], priority: 70)]
    public function gpxAction(
        Ride $ride,
        BlockedCityRepository $blockedCityRepository,
        RideRouteRepository $rideRouteRepository,
        RideRouteGpx $rideRouteGpx,
    ): Response {
        $this->denyBlockedCity($ride, $blockedCityRepository);

        $rideRoute = $ride->isEnabled() ? $rideRouteRepository->findActiveForRide($ride) : null;

        if (null === $rideRoute) {
            throw $this->createNotFoundException();
        }

        $response = new Response($rideRouteGpx->write($ride, $rideRoute));
        $response->headers->set('Content-Type', 'application/gpx+xml');
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, RideRouteGpx::filename($ride)));
        // Ein entfernter oder ersetzter Verlauf soll sofort weg sein, nicht erst nach einer Frist.
        $response->headers->addCacheControlDirective('no-cache');

        return $response;
    }

    private function denyBlockedCity(Ride $ride, BlockedCityRepository $blockedCityRepository): void
    {
        $city = $ride->getCity();

        if (null === $city || null !== $blockedCityRepository->findCurrentCityBlock($city)) {
            throw $this->createNotFoundException();
        }
    }

    private function removeForm(FormFactoryInterface $formFactory, ObjectRouterInterface $objectRouter, Ride $ride): FormInterface
    {
        return $formFactory->createNamed('', RideRouteRemoveType::class, null, [
            'action' => $objectRouter->generate($ride, 'caldera_criticalmass_ride_route_remove'),
            'csrf_token_id' => sprintf('ride_route_remove_%d', $ride->getId()),
        ]);
    }

    /**
     * Zwei Grenzen je Konto: track_edit gegen Skripte, ride_route_change für den ganzen Tag.
     * Die Tagesgrenze gilt nicht für die Administration.
     */
    private function throttleChange(RateLimiterFactoryInterface $trackEditLimiter, RateLimiterFactoryInterface $rideRouteChangeLimiter): void
    {
        $this->throttle($trackEditLimiter);

        if (!$this->isGranted('ROLE_ADMIN')) {
            $this->throttle($rideRouteChangeLimiter);
        }
    }
}
