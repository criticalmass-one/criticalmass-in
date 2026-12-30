<?php declare(strict_types=1);

namespace App\Controller\Activity;

use App\Controller\AbstractController;
use App\Criticalmass\PlaceSuggest\PlaceSuggesterInterface;
use App\Criticalmass\PlannedRoute\PlannedRouteEditException;
use App\Criticalmass\PlannedRoute\PlannedRouteEditor;
use App\Criticalmass\PlannedRoute\PlannedRouteGpxWriter;
use App\Criticalmass\PlannedRoute\PlannedRouteImporter;
use App\Criticalmass\PlannedRoute\PlannedRouteImportException;
use App\Criticalmass\PlannedRoute\RouteGeometry;
use App\Criticalmass\PlannedRoute\Routing\RoutingPreference;
use App\Criticalmass\PlannedRoute\Routing\RoutingProfile;
use App\Criticalmass\PlannedRoute\Routing\SegmentRouterInterface;
use App\Criticalmass\Upload\Quota\UploadQuota;
use App\Criticalmass\Util\PageNumber;
use App\Entity\PlannedRoute;
use App\Entity\User;
use App\Form\Type\PlannedRouteDeleteType;
use App\Form\Type\PlannedRouteImportType;
use App\Form\Type\PlannedRouteTitleType;
use App\Form\Type\PlannedRouteType;
use App\Repository\ActivityRepository;
use App\Repository\PlannedRouteRepository;
use Doctrine\Persistence\ManagerRegistry;
use Knp\Component\Pager\PaginatorInterface;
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

    /** Unter diesem Namen merkt sich die Sitzung je Route, welcher Entwurf mit dem Speichern erledigt ist. */
    private const string SAVED_DRAFT = 'planned_route_saved_draft_';

    /** Unter diesem Namen merkt sich die Sitzung je Route, dass sie eben im Editor entstanden ist und noch ihren automatischen Titel trägt. */
    private const string FRESH = 'planned_route_fresh_';

    public function __construct(
        ManagerRegistry $managerRegistry,
        private readonly ActivityRepository $activityRepository,
        private readonly PlaceSuggesterInterface $placeSuggester,
    )
    {
        parent::__construct($managerRegistry);
    }

    #[Route('/aktivitaeten/routen', name: 'caldera_planned_route_list', methods: ['GET'], priority: 260)]
    public function listAction(Request $request, #[CurrentUser] User $user, PlannedRouteRepository $repository, PaginatorInterface $paginator): Response
    {
        $routes = $paginator->paginate(
            $repository->createListQueryBuilder($user),
            PageNumber::fromRequest($request),
            self::PER_PAGE,
        );

        return $this->keepPrivate($this->render('PlannedRoute/list.html.twig', [
            'routes' => $routes,
        ]));
    }

    #[Route('/aktivitaeten/routen/import', name: 'caldera_planned_route_import', methods: ['GET', 'POST'], priority: 260)]
    public function importAction(
        Request $request,
        #[CurrentUser] User $user,
        PlannedRouteImporter $importer,
        PlannedRouteRepository $repository,
        UploadQuota $uploadQuota,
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

                if ($uploadQuota->isExhausted($user, (int) $file->getSize())) {
                    throw new PlannedRouteImportException(UploadQuota::MESSAGE_EXHAUSTED);
                }

                if ($repository->isFull($user)) {
                    throw new PlannedRouteImportException(PlannedRouteRepository::MESSAGE_FULL);
                }

                $route = $importer->import($user, $file->getPathname(), $file->getClientOriginalName(), $form->get('title')->getData());

                $manager = $this->managerRegistry->getManager();
                $manager->persist($route);
                $manager->flush();
                $uploadQuota->record($user, (int) $file->getSize());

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
        PlannedRouteRepository $repository,
        PlannedRouteEditor $editor,
        SegmentRouterInterface $router,
        #[Target] RateLimiterFactoryInterface $trackEditLimiter,
    ): Response {
        $plannedRoute = (new PlannedRoute())->setUser($user)->setSource(PlannedRoute::SOURCE_EDITOR);

        return $this->edit($request, $plannedRoute, $repository, $editor, $router, $trackEditLimiter);
    }

    #[Route('/aktivitaeten/routen/{id}/bearbeiten', name: 'caldera_planned_route_edit', requirements: ['id' => self::ID], methods: ['GET', 'POST'], priority: 260)]
    public function editAction(
        int $id,
        Request $request,
        #[CurrentUser] User $user,
        PlannedRouteRepository $repository,
        PlannedRouteEditor $editor,
        SegmentRouterInterface $router,
        #[Target] RateLimiterFactoryInterface $trackEditLimiter,
    ): Response {
        return $this->edit($request, $this->findOwnRoute($id, $user, $repository), $repository, $editor, $router, $trackEditLimiter);
    }

    #[Route('/aktivitaeten/routen/{id}', name: 'caldera_planned_route_view', requirements: ['id' => self::ID], methods: ['GET'], priority: 260)]
    public function viewAction(int $id, Request $request, #[CurrentUser] User $user, PlannedRouteRepository $repository, FormFactoryInterface $formFactory): Response
    {
        $plannedRoute = $this->findOwnRoute($id, $user, $repository);

        // Kommt die Seite nach dem Speichern aus dem Editor, ist dessen Entwurf erledigt:
        // Der Browser räumt ihn weg, sobald er diese Antwort zeichnet — nicht vorher.
        $savedDraft = $request->hasSession() ? $request->getSession()->remove(self::SAVED_DRAFT . $id) : null;

        // Einmal nach dem Anlegen: Das Titelfeld steht leer oben, der automatische Titel ist nur Platzhalter.
        $fresh = $request->hasSession() && true === $request->getSession()->remove(self::FRESH . $id);

        return $this->view($plannedRoute, $this->titleForm($plannedRoute, $fresh ? '' : null), $formFactory, is_string($savedDraft) ? $savedDraft : '', $fresh);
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
    public function renameAction(int $id, Request $request, #[CurrentUser] User $user, PlannedRouteRepository $repository, FormFactoryInterface $formFactory): Response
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

        return $this->view($plannedRoute, $form, $formFactory);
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
     *
     * Jede Absage zeichnet das Formular mit dem abgeschickten Stand neu, auch die der
     * Drossel: Eine Fehlerseite an dieser Stelle kostete die gezeichnete Route.
     */
    private function edit(
        Request $request,
        PlannedRoute $plannedRoute,
        PlannedRouteRepository $repository,
        PlannedRouteEditor $editor,
        SegmentRouterInterface $router,
        RateLimiterFactoryInterface $trackEditLimiter,
    ): Response {
        // Vor dem Speichern: Der Schlüssel hängt am Stand, mit dem der Editor geöffnet wurde.
        $draftKey = $this->draftKey($plannedRoute);

        $form = $this->createForm(PlannedRouteType::class, $editor->formData($plannedRoute));
        $form->handleRequest($request);

        $retryAfter = $form->isSubmitted() && $form->isValid() ? $this->secondsUntilAccepted($trackEditLimiter) : null;

        if (null !== $retryAfter) {
            $form->addError(new FormError(self::MESSAGE_THROTTLED));
        }

        if ($form->isSubmitted() && null === $plannedRoute->getId() && $repository->isFull($plannedRoute->getUser())) {
            $form->addError(new FormError(PlannedRouteRepository::MESSAGE_FULL));
        }

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $isNew = null === $plannedRoute->getId();

                $editor->apply(
                    $plannedRoute,
                    (string) $form->get('polyline')->getData(),
                    (string) $form->get('waypoints')->getData(),
                    (string) $form->get('elevations')->getData(),
                    (string) $form->get('profile')->getData(),
                    (string) $form->get('preference')->getData(),
                );

                // Der Editor hat kein Titelfeld: Eine neue Route bekommt ihren Titel hier, eine vorhandene behält ihn.
                if ($isNew) {
                    $plannedRoute->setTitle(PlannedRoute::defaultTitle($plannedRoute->getCreatedAt()));
                }

                $manager = $this->managerRegistry->getManager();
                $manager->persist($plannedRoute);
                $manager->flush();

                if ($request->hasSession()) {
                    $request->getSession()->set(self::SAVED_DRAFT . $plannedRoute->getId(), $draftKey);

                    if ($isNew) {
                        $request->getSession()->set(self::FRESH . $plannedRoute->getId(), true);
                    }
                }

                return $this->keepPrivate($this->redirectToRoute('caldera_planned_route_view', ['id' => $plannedRoute->getId()]));
            } catch (PlannedRouteEditException $exception) {
                $form->addError(new FormError($exception->getMessage()));
            }
        }

        $response = $this->render('PlannedRoute/edit.html.twig', [
            'route' => $plannedRoute,
            'form' => $form,
            'heatUrls' => $this->heatUrls($plannedRoute->getUser()),
            'draftKey' => $draftKey,
            'routing' => $router->isAvailable(),
            // Ohne Dienst für Ortsvorschläge sucht das Feld nur auf Enter und Knopf.
            'placeSuggest' => $this->placeSuggester->isAvailable(),
            // Wo eine neue Route anfängt, wenn die Heatmap nichts vorgibt: bei der zuletzt geänderten.
            'fallbackBounds' => null === $plannedRoute->getId() ? $this->latestBounds($plannedRoute->getUser(), $repository) : null,
        ]);

        if (null !== $retryAfter) {
            $response->setStatusCode(Response::HTTP_TOO_MANY_REQUESTS);
            $response->headers->set('Retry-After', (string) $retryAfter);
        }

        return $this->keepPrivate($response);
    }

    /**
     * Die Grenzen der zuletzt geänderten Route, grob gerundet. Sie stehen nur im HTML der
     * privaten Seite, nie in einem Log.
     *
     * @return array{array{float, float}, array{float, float}}|null
     */
    private function latestBounds(User $user, PlannedRouteRepository $repository): ?array
    {
        $latest = $repository->findLatestWithCourse($user);

        return null !== $latest ? RouteGeometry::bounds(RouteGeometry::decode((string) $latest->getPolyline())) : null;
    }

    private function view(PlannedRoute $plannedRoute, FormInterface $titleForm, FormFactoryInterface $formFactory, string $savedDraft = '', bool $fresh = false): Response
    {
        $preference = RoutingPreference::tryFrom((string) $plannedRoute->getPreference());

        return $this->keepPrivate($this->render('PlannedRoute/view.html.twig', [
            'route' => $plannedRoute,
            'titleForm' => $titleForm,
            'deleteForm' => $this->deleteForm($formFactory, $plannedRoute)->createView(),
            'heatUrls' => $this->heatUrls($plannedRoute->getUser()),
            'savedDraft' => $savedDraft,
            'fresh' => $fresh,
            // Bei der kürzesten Strecke hat das Radprofil nicht gewirkt.
            'profile' => RoutingPreference::Shortest === $preference ? null : RoutingProfile::tryFrom((string) $plannedRoute->getProfile()),
            // „Ausgewogen“ ist der gewöhnliche Fall und keine eigene Angabe wert.
            'preference' => RoutingPreference::DEFAULT === $preference ? null : $preference,
            // Das Höhenprofil: dieselbe Form wie die Messreihen einer Aufzeichnung.
            'series' => RouteGeometry::profileSeries(RouteGeometry::decode($plannedRoute->getPolyline(), $plannedRoute->getElevations())),
        ]));
    }

    /**
     * Die Adressen, von denen die Karte die eigene Heatmap unter der Route holt: eine je
     * Jahr, das jüngste zuerst.
     *
     * @return list<string>
     */
    private function heatUrls(User $user): array
    {
        return array_map(
            fn (int $year): string => $this->generateUrl('caldera_activity_heatmap_tracks', ['year' => $year]),
            $this->activityRepository->findYearsNewestFirst($user),
        );
    }

    /**
     * Unter diesem Schlüssel hält der Editor seinen Entwurf im Browser: je Konto (auf
     * einem geteilten Gerät bekommt der Nächste ihn nicht zu sehen) und je Stand der
     * Route (nach dem Speichern passt ein alter Entwurf nicht mehr).
     */
    private function draftKey(PlannedRoute $plannedRoute): string
    {
        $userId = (int) $plannedRoute->getUser()->getId();

        return null !== $plannedRoute->getId()
            ? sprintf('%d-%d-%d', $userId, $plannedRoute->getId(), $plannedRoute->getUpdatedAt()->getTimestamp())
            : sprintf('%d-neu', $userId);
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

    /** `$value` belegt das Feld anders vor als mit dem gespeicherten Titel. */
    private function titleForm(PlannedRoute $plannedRoute, ?string $value = null): FormInterface
    {
        return $this->createForm(PlannedRouteTitleType::class, ['title' => $value ?? $plannedRoute->getTitle()], [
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
}
