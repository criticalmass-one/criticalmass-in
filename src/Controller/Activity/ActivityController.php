<?php declare(strict_types=1);

namespace App\Controller\Activity;

use App\Controller\AbstractController;
use App\Criticalmass\Activity\ActivityAnalysisProvider;
use App\Criticalmass\Activity\Calendar\ActivityCalendarBuilder;
use App\Criticalmass\Activity\Power\PowerRecordProvider;
use App\Criticalmass\Util\PageNumber;
use App\Entity\Activity;
use App\Entity\User;
use App\Form\Type\ActivityFilterType;
use App\Form\Type\UserHeatmapFilterType;
use App\Repository\ActivityRepository;
use Knp\Component\Pager\PaginatorInterface;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Die eigenen Aktivitäten: Liste und Einzelansicht. Jede Aktivität sieht nur, wem sie
 * gehört — auch Admins nicht, und wer fremde Nummern probiert, bekommt 404 statt 403.
 * Keine Antwort darf in einem Zwischenspeicher landen.
 */
#[IsGranted('ROLE_ACTIVITIES')]
class ActivityController extends AbstractController
{
    private const int PER_PAGE = 50;

    #[Route('/aktivitaeten', name: 'caldera_activity_list', methods: ['GET'], priority: 260)]
    public function listAction(Request $request, #[CurrentUser] User $user, ActivityRepository $repository, PaginatorInterface $paginator): Response
    {
        $form = $this->createForm(ActivityFilterType::class, null, [
            'sports' => $repository->findSports($user),
            'years' => $repository->findYearsNewestFirst($user),
        ]);
        $form->handleRequest($request);

        // Ein unbekannter Wert in der Adresse gilt als kein Filter, nicht als Fehler.
        $filter = $form->isSubmitted() && $form->isValid() ? $form->getData() : [];
        $sport = $filter['sport'] ?? null;
        $year = $filter['year'] ?? null;

        return $this->keepPrivate($this->render('Activity/list.html.twig', [
            'activities' => $paginator->paginate(
                $repository->createListQueryBuilder($user, $sport, $year),
                PageNumber::fromRequest($request),
                self::PER_PAGE,
            ),
            'totals' => $repository->totals($user, $sport, $year),
            // Als View: Ein unbekannter Filterwert soll die Liste zeigen, nicht mit 422 antworten.
            'form' => $form->createView(),
        ]));
    }

    /**
     * Die Nummer bewusst nicht als Entity-Argument, siehe PlannedRouteController::findOwnRoute():
     * Der Resolver liefe vor der Rollenprüfung.
     */
    #[Route('/aktivitaeten/{id}', name: 'caldera_activity_view', requirements: ['id' => '\d+'], methods: ['GET'], priority: 260)]
    public function viewAction(int $id, #[CurrentUser] User $user, ActivityRepository $repository, ActivityAnalysisProvider $analysisProvider): Response
    {
        $activity = $repository->find($id);

        if (!$activity instanceof Activity || $activity->getUser()->getId() !== $user->getId()) {
            throw $this->createNotFoundException();
        }

        return $this->keepPrivate($this->render('Activity/view.html.twig', [
            'activity' => $activity,
            'analysis' => $analysisProvider->analyze($activity),
        ]));
    }

    #[Route('/aktivitaeten/leistung', name: 'caldera_activity_power', methods: ['GET'], priority: 260)]
    public function powerAction(Request $request, #[CurrentUser] User $user, ActivityRepository $repository, PowerRecordProvider $provider): Response
    {
        $form = $this->createForm(ActivityFilterType::class, null, [
            'sports' => $repository->findSports($user),
            'years' => $repository->findYearsNewestFirst($user),
        ]);
        $form->handleRequest($request);

        $filter = $form->isSubmitted() && $form->isValid() ? $form->getData() : [];
        $sport = $filter['sport'] ?? null;
        $year = $filter['year'] ?? null;

        return $this->keepPrivate($this->render('Activity/power.html.twig', [
            'records' => $provider->records($user, $sport, $year),
            'allTimeRecords' => null !== $year ? $provider->records($user, $sport) : [],
            'year' => $year,
            'form' => $form->createView(),
        ]));
    }

    #[Route('/aktivitaeten/heatmap', name: 'caldera_activity_heatmap', methods: ['GET'], priority: 260)]
    public function heatmapAction(#[CurrentUser] User $user, ActivityRepository $repository, FormFactoryInterface $formFactory): Response
    {
        $years = $repository->findYearsNewestFirst($user);

        return $this->keepPrivate($this->render('Activity/heatmap.html.twig', [
            'form' => $formFactory->createNamed('', UserHeatmapFilterType::class, null, [
                'years' => $years,
                'sports' => $repository->findSports($user),
            ])->createView(),
            'years' => $years,
        ]));
    }

    /**
     * Jahresweise, weil der ganze Bestand mehrere Megabyte groß ist; der Browser holt
     * alle Jahre nacheinander und filtert danach selbst.
     */
    #[Route('/aktivitaeten/heatmap/{year}', name: 'caldera_activity_heatmap_tracks', requirements: ['year' => '\d{4}'], methods: ['GET'], priority: 260)]
    public function heatmapTracksAction(int $year, #[CurrentUser] User $user, ActivityRepository $repository): JsonResponse
    {
        $response = new JsonResponse(['tracks' => array_map(static fn (array $row): array => [
            'date' => (clone $row['startedAt'])->setTimezone(new \DateTimeZone($row['timezone']))->format('Y-m-d'),
            'sport' => $row['sport']->value,
            'polyline' => $row['polyline'],
        ], $repository->findHeatmapRows($user, $year))]);
        $this->keepPrivate($response);

        return $response;
    }

    #[Route('/aktivitaeten/kalender', name: 'caldera_activity_calendar', methods: ['GET'], priority: 260)]
    public function calendarAction(#[CurrentUser] User $user, ActivityRepository $repository): Response
    {
        $yearRange = $repository->findYearRange($user);

        return $this->keepPrivate($this->redirectToRoute('caldera_activity_calendar_year', ['year' => $yearRange[1] ?? (int) date('Y', time())]));
    }

    #[Route('/aktivitaeten/kalender/{year}', name: 'caldera_activity_calendar_year', requirements: ['year' => '\d{4}'], methods: ['GET'], priority: 260)]
    public function calendarYearAction(int $year, #[CurrentUser] User $user, ActivityRepository $repository, ActivityCalendarBuilder $builder): Response
    {
        return $this->keepPrivate($this->render('Activity/calendar_year.html.twig', [
            'calendar' => $builder->year($user, $year),
            'yearRange' => $repository->findYearRange($user),
        ]));
    }

    #[Route('/aktivitaeten/kalender/{year}/{month}', name: 'caldera_activity_calendar_month', requirements: ['year' => '\d{4}', 'month' => '0[1-9]|1[0-2]'], methods: ['GET'], priority: 260)]
    public function calendarMonthAction(int $year, int $month, #[CurrentUser] User $user, ActivityCalendarBuilder $builder): Response
    {
        return $this->keepPrivate($this->render('Activity/calendar_month.html.twig', [
            'calendar' => $builder->month($user, $year, $month),
        ]));
    }
}
