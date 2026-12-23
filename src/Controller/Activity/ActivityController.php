<?php declare(strict_types=1);

namespace App\Controller\Activity;

use App\Criticalmass\Activity\ActivityAnalysisProvider;
use App\Entity\Activity;
use App\Entity\User;
use App\Form\Type\ActivityFilterType;
use App\Repository\ActivityRepository;
use Knp\Component\Pager\PaginatorInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Die eigenen Aktivitäten: Liste und Einzelansicht. Jede Aktivität sieht nur, wem sie
 * gehört — auch Admins nicht, und wer fremde Nummern probiert, bekommt 404 statt 403.
 */
#[IsGranted('ROLE_ACTIVITIES')]
class ActivityController extends AbstractController
{
    private const int PER_PAGE = 50;

    #[Route('/aktivitaeten', name: 'caldera_activity_list', methods: ['GET'], priority: 260)]
    public function listAction(Request $request, #[CurrentUser] User $user, ActivityRepository $repository, PaginatorInterface $paginator): Response
    {
        $yearRange = $repository->findYearRange($user);

        $form = $this->createForm(ActivityFilterType::class, null, [
            'sports' => $repository->findSports($user),
            'years' => null !== $yearRange ? range($yearRange[1], $yearRange[0]) : [],
        ]);
        $form->handleRequest($request);

        // Ein unbekannter Wert in der Adresse gilt als kein Filter, nicht als Fehler.
        $filter = $form->isSubmitted() && $form->isValid() ? $form->getData() : [];
        $sport = $filter['sport'] ?? null;
        $year = $filter['year'] ?? null;

        return $this->render('Activity/list.html.twig', [
            'activities' => $paginator->paginate(
                $repository->createListQueryBuilder($user, $sport, $year),
                max(1, $request->query->getInt('page', 1)),
                self::PER_PAGE,
            ),
            'totals' => $repository->totals($user, $sport, $year),
            // Als View: Ein unbekannter Filterwert soll die Liste zeigen, nicht mit 422 antworten.
            'form' => $form->createView(),
        ]);
    }

    #[Route('/aktivitaeten/{id}', name: 'caldera_activity_view', requirements: ['id' => '\d+'], methods: ['GET'], priority: 260)]
    public function viewAction(Activity $activity, #[CurrentUser] User $user, ActivityAnalysisProvider $analysisProvider): Response
    {
        if ($activity->getUser()->getId() !== $user->getId()) {
            throw $this->createNotFoundException();
        }

        return $this->render('Activity/view.html.twig', [
            'activity' => $activity,
            'analysis' => $analysisProvider->analyze($activity),
        ]);
    }
}
