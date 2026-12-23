<?php declare(strict_types=1);

namespace App\Controller\Activity;

use App\Controller\AbstractController;
use App\Criticalmass\PlannedRoute\PlannedRouteEditException;
use App\Criticalmass\PlannedRoute\PlannedRouteEditor;
use App\Criticalmass\PlannedRoute\PlannedRouteGpxWriter;
use App\Criticalmass\PlannedRoute\PlannedRouteImporter;
use App\Criticalmass\PlannedRoute\PlannedRouteImportException;
use App\Criticalmass\PlannedRoute\Routing\SegmentRouterInterface;
use App\Entity\PlannedRoute;
use App\Entity\User;
use App\Form\Type\PlannedRouteDeleteType;
use App\Form\Type\PlannedRouteImportType;
use App\Form\Type\PlannedRouteTitleType;
use App\Form\Type\PlannedRouteType;
use App\Repository\ActivityRepository;
use App\Repository\PlannedRouteRepository;
use Knp\Component\Pager\Exception\InvalidValueException;
use Knp\Component\Pager\PaginatorInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Die eigenen geplanten Routen: Liste, GPX-Import, Editor, Ansicht, GPX-Download, Umbenennen
 * und Löschen. Privat wie Aktivitäten — nur der Besitzer sieht eine Route, auch Admins nicht,
 * fremde Nummern ergeben 404, und keine Antwort darf in einem Zwischenspeicher landen.
 *
 * `{id}` hat höchstens neun Ziffern: Eine längere Nummer sprengt die Integer-Spalte, und
 * der IdOutOfRangeSubscriber fängt das nur bei GET ab, nicht beim Löschen und Umbenennen.
 */
#[IsGranted('ROLE_ACTIVITIES')]
class PlannedRouteController extends AbstractController
{
    private const int PER_PAGE = 50;
    private const string ID = '\d{1,9}';

    #[Route('/aktivitaeten/routen', name: 'caldera_planned_route_list', methods: ['GET'], priority: 260)]
    public function listAction(Request $request, #[CurrentUser] User $user, PlannedRouteRepository $repository, PaginatorInterface $paginator): Response
    {
        // Die Liste hat weder Sortierlinks noch einen Filter. Ohne diese Angaben nähme der
        // Paginator `?sort=` und `?filterField=` trotzdem an: jede Spalte, und ein
        // unbekannter Name wäre ein Serverfehler.
        try {
            $routes = $paginator->paginate(
                $repository->createListQueryBuilder($user),
                max(1, $request->query->getInt('page', 1)),
                self::PER_PAGE,
                [
                    PaginatorInterface::SORT_FIELD_PARAMETER_NAME => null,
                    PaginatorInterface::SORT_DIRECTION_PARAMETER_NAME => null,
                    PaginatorInterface::FILTER_FIELD_ALLOW_LIST => [],
                ],
            );
        } catch (InvalidValueException $exception) {
            throw new BadRequestHttpException('', $exception);
        }

        return $this->keepPrivate($this->render('PlannedRoute/list.html.twig', [
            'routes' => $routes,
        ]));
    }

    #[Route('/aktivitaeten/routen/import', name: 'caldera_planned_route_import', methods: ['GET', 'POST'], priority: 260)]
    public function importAction(
        Request $request,
        #[CurrentUser] User $user,
        PlannedRouteImporter $importer,
        #[Target] RateLimiterFactoryInterface $uploadLimiter,
    ): Response {
        $form = $this->createForm(PlannedRouteImportType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->throttle($uploadLimiter);

            $file = $form->get('file')->getData();

            try {
                // Ein Upload jenseits von upload_max_filesize kommt ohne temporäre Datei an.
                if (!$file instanceof UploadedFile || !$file->isValid()) {
                    throw new PlannedRouteImportException(PlannedRouteImporter::MESSAGE_NOT_GPX);
                }

                $route = $importer->import($user, $file->getPathname(), $file->getClientOriginalName(), $form->get('title')->getData());

                $manager = $this->managerRegistry->getManager();
                $manager->persist($route);
                $manager->flush();

                return $this->keepPrivate($this->redirectToRoute('caldera_planned_route_view', ['id' => $route->getId()]));
            } catch (PlannedRouteImportException $exception) {
                $form->get('file')->addError(new FormError($exception->getMessage()));
            }
        }

        return $this->keepPrivate($this->render('PlannedRoute/import.html.twig', [
            'form' => $form,
        ]));
    }

    #[Route('/aktivitaeten/routen/neu', name: 'caldera_planned_route_new', methods: ['GET', 'POST'], priority: 260)]
    public function newAction(
        Request $request,
        #[CurrentUser] User $user,
        PlannedRouteEditor $editor,
        SegmentRouterInterface $router,
        ActivityRepository $activityRepository,
        #[Target] RateLimiterFactoryInterface $trackEditLimiter,
    ): Response {
        $plannedRoute = (new PlannedRoute())->setUser($user)->setSource(PlannedRoute::SOURCE_EDITOR);

        return $this->edit($request, $plannedRoute, $editor, $router, $activityRepository, $trackEditLimiter);
    }

    #[Route('/aktivitaeten/routen/{id}/bearbeiten', name: 'caldera_planned_route_edit', requirements: ['id' => self::ID], methods: ['GET', 'POST'], priority: 260)]
    public function editAction(
        int $id,
        Request $request,
        #[CurrentUser] User $user,
        PlannedRouteRepository $repository,
        PlannedRouteEditor $editor,
        SegmentRouterInterface $router,
        ActivityRepository $activityRepository,
        #[Target] RateLimiterFactoryInterface $trackEditLimiter,
    ): Response {
        return $this->edit($request, $this->findOwnRoute($id, $user, $repository), $editor, $router, $activityRepository, $trackEditLimiter);
    }

    #[Route('/aktivitaeten/routen/{id}', name: 'caldera_planned_route_view', requirements: ['id' => self::ID], methods: ['GET'], priority: 260)]
    public function viewAction(int $id, #[CurrentUser] User $user, PlannedRouteRepository $repository, ActivityRepository $activityRepository, FormFactoryInterface $formFactory): Response
    {
        $plannedRoute = $this->findOwnRoute($id, $user, $repository);

        return $this->view($plannedRoute, $this->titleForm($plannedRoute), $formFactory, $activityRepository);
    }

    #[Route('/aktivitaeten/routen/{id}/gpx', name: 'caldera_planned_route_gpx', requirements: ['id' => self::ID], methods: ['GET'], priority: 260)]
    public function gpxAction(int $id, #[CurrentUser] User $user, PlannedRouteRepository $repository, PlannedRouteGpxWriter $writer): Response
    {
        $plannedRoute = $this->findOwnRoute($id, $user, $repository);

        $filename = trim((string) preg_replace('/[\/\\\\%]+/', ' ', $plannedRoute->getTitle()));
        $filename = ('' !== $filename ? $filename : 'Route') . '.gpx';
        $fallback = trim((string) preg_replace('/[^A-Za-z0-9 ._-]+/', '_', $filename));

        $response = new Response($writer->write($plannedRoute));
        $response->headers->set('Content-Type', 'application/gpx+xml');
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename, $fallback));

        return $this->keepPrivate($response);
    }

    #[Route('/aktivitaeten/routen/{id}/umbenennen', name: 'caldera_planned_route_rename', requirements: ['id' => self::ID], methods: ['POST'], priority: 260)]
    public function renameAction(int $id, Request $request, #[CurrentUser] User $user, PlannedRouteRepository $repository, ActivityRepository $activityRepository, FormFactoryInterface $formFactory): Response
    {
        $plannedRoute = $this->findOwnRoute($id, $user, $repository);

        $form = $this->titleForm($plannedRoute);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $plannedRoute->setTitle((string) $form->get('title')->getData())->touch();
            $this->managerRegistry->getManager()->flush();

            return $this->keepPrivate($this->redirectToRoute('caldera_planned_route_view', ['id' => $plannedRoute->getId()]));
        }

        if (!$form->isSubmitted()) {
            return $this->keepPrivate($this->redirectToRoute('caldera_planned_route_view', ['id' => $plannedRoute->getId()]));
        }

        return $this->view($plannedRoute, $form, $formFactory, $activityRepository);
    }

    /**
     * Löscht die Zeile wirklich. Sonst gilt im Projekt „nur deaktivieren“; für eigene
     * private Routen ist das Löschen ausdrücklich so entschieden — es sind die Daten des
     * Nutzers, und eine Tour hält ihre eigene Kopie.
     */
    #[Route('/aktivitaeten/routen/{id}/loeschen', name: 'caldera_planned_route_delete', requirements: ['id' => self::ID], methods: ['POST'], priority: 260)]
    public function deleteAction(int $id, Request $request, #[CurrentUser] User $user, PlannedRouteRepository $repository, FormFactoryInterface $formFactory): Response
    {
        $plannedRoute = $this->findOwnRoute($id, $user, $repository);

        // Ausdrücklich abgesendet: Ein Formular ohne Namensraum gilt handleRequest() nur als
        // abgeschickt, wenn der Knopf mitreist — das Token allein soll aber genügen.
        $form = $this->deleteForm($formFactory, $plannedRoute);
        $form->submit($request->request->all());

        if (!$form->isValid()) {
            $this->addFlash('danger', 'Das Formular war abgelaufen. Bitte noch einmal versuchen.');

            return $this->keepPrivate($this->redirectToRoute('caldera_planned_route_view', ['id' => $plannedRoute->getId()]));
        }

        $manager = $this->managerRegistry->getManager();
        $manager->remove($plannedRoute);
        $manager->flush();

        $this->addFlash('success', 'Die Route ist gelöscht.');

        return $this->keepPrivate($this->redirectToRoute('caldera_planned_route_list'));
    }

    /**
     * Der Editor für eine neue oder eine vorhandene Route. Der Browser schickt den ganzen
     * Stand in versteckten Feldern; was daraus wird, entscheidet der PlannedRouteEditor.
     */
    private function edit(
        Request $request,
        PlannedRoute $plannedRoute,
        PlannedRouteEditor $editor,
        SegmentRouterInterface $router,
        ActivityRepository $activityRepository,
        RateLimiterFactoryInterface $trackEditLimiter,
    ): Response {
        $form = $this->createForm(PlannedRouteType::class, $editor->formData($plannedRoute));
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->throttle($trackEditLimiter);

            try {
                $editor->apply(
                    $plannedRoute,
                    (string) $form->get('polyline')->getData(),
                    (string) $form->get('waypoints')->getData(),
                    (string) $form->get('elevations')->getData(),
                );
                $plannedRoute->setTitle((string) $form->get('title')->getData());

                $manager = $this->managerRegistry->getManager();
                $manager->persist($plannedRoute);
                $manager->flush();

                return $this->keepPrivate($this->redirectToRoute('caldera_planned_route_view', ['id' => $plannedRoute->getId()]));
            } catch (PlannedRouteEditException $exception) {
                $form->addError(new FormError($exception->getMessage()));
            }
        }

        return $this->keepPrivate($this->render('PlannedRoute/edit.html.twig', [
            'route' => $plannedRoute,
            'form' => $form,
            'heatmapYears' => $this->heatmapYears($plannedRoute->getUser(), $activityRepository),
            'routing' => $router->isAvailable(),
        ]));
    }

    private function view(PlannedRoute $plannedRoute, FormInterface $titleForm, FormFactoryInterface $formFactory, ActivityRepository $activityRepository): Response
    {
        return $this->keepPrivate($this->render('PlannedRoute/view.html.twig', [
            'route' => $plannedRoute,
            'titleForm' => $titleForm,
            'deleteForm' => $this->deleteForm($formFactory, $plannedRoute)->createView(),
            'heatmapYears' => $this->heatmapYears($plannedRoute->getUser(), $activityRepository),
        ]));
    }

    /**
     * Die Jahre, aus denen der Nutzer Aktivitäten hat, das jüngste zuerst: In dieser
     * Reihenfolge holt die Karte die Heatmap unter der Route.
     *
     * @return list<int>
     */
    private function heatmapYears(User $user, ActivityRepository $activityRepository): array
    {
        $yearRange = $activityRepository->findYearRange($user);

        return null !== $yearRange ? range($yearRange[1], $yearRange[0]) : [];
    }

    /**
     * Bewusst von Hand und nicht als Entity-Argument: Der Resolver liefe vor der
     * Rollenprüfung, und wer die Rolle nicht hat, könnte an 403 oder 404 ablesen, welche
     * Nummern vergeben sind. So gibt es eine Antwort je Nummer nur für den Besitzer.
     */
    private function findOwnRoute(int $id, User $user, PlannedRouteRepository $repository): PlannedRoute
    {
        $plannedRoute = $repository->find($id);

        if (!$plannedRoute instanceof PlannedRoute || $plannedRoute->getUser()->getId() !== $user->getId()) {
            throw $this->createNotFoundException();
        }

        return $plannedRoute;
    }

    private function titleForm(PlannedRoute $plannedRoute): FormInterface
    {
        return $this->createForm(PlannedRouteTitleType::class, ['title' => $plannedRoute->getTitle()], [
            'action' => $this->generateUrl('caldera_planned_route_rename', ['id' => $plannedRoute->getId()]),
        ]);
    }

    private function deleteForm(FormFactoryInterface $formFactory, PlannedRoute $plannedRoute): FormInterface
    {
        return $formFactory->createNamed('', PlannedRouteDeleteType::class, null, [
            'action' => $this->generateUrl('caldera_planned_route_delete', ['id' => $plannedRoute->getId()]),
            'csrf_token_id' => sprintf('planned_route_delete_%d', $plannedRoute->getId()),
        ]);
    }

    private function keepPrivate(Response $response): Response
    {
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
