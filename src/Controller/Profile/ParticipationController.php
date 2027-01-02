<?php declare(strict_types=1);

namespace App\Controller\Profile;

use App\Controller\AbstractController;
use App\Criticalmass\Participation\CityList\ParticipationCityListFactoryInterface;
use App\Criticalmass\Profile\ParticipationTable\TableGeneratorInterface;
use App\Criticalmass\Profile\Streak\StreakGeneratorInterface;
use App\Entity\Participation;
use App\Event\Participation\ParticipationDeletedEvent;
use App\Event\Participation\ParticipationUpdatedEvent;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class ParticipationController extends AbstractController
{
    #[IsGranted('ROLE_USER')]
    #[Route(
        '/profile/participation/list',
        name: 'criticalmass_user_participation_list',
        priority: 180
    )]
    public function listAction(
        ManagerRegistry $registry,
        TableGeneratorInterface $tableGenerator,
        StreakGeneratorInterface $streakGenerator,
        ParticipationCityListFactoryInterface $participationCityListFactory,
        ?UserInterface $user = null
    ): Response {
        $streakGenerator->setUser($user);

        $repository = $this->managerRegistry->getRepository(Participation::class);

        $participationTable = $tableGenerator
            ->setUser($user)
            ->generate()
            ->getTable();

        $participationCityList = $participationCityListFactory
            ->buildForUser($user)
            ->sort()
            ->getParticipationCityList();

        return $this->render('Participation/list.html.twig', [
            'participationYesList' => $repository->findByUser($user, true),
            'participationMaybeList' => $repository->findByUser($user, false, true),
            'participationNoList' => $repository->findByUser($user, false, false, true),
            'participationTable' => $participationTable,
            'currentStreak' => $streakGenerator->calculateCurrentStreak(new \DateTime(), true),
            'longestStreak' => $streakGenerator->calculateLongestStreak(),
            'participationCityList' => $participationCityList->getList(),
        ]);
    }

    #[IsGranted('cancel', 'participation')]
    #[Route(
        '/profile/participation/{id}/update',
        requirements: ['id' => '\d+'],
        name: 'criticalmass_user_participation_update',
        methods: ['POST'],
        priority: 180
    )]
    public function updateAction(
        Request $request,
        ManagerRegistry $registry,
        EventDispatcherInterface $eventDispatcher,
        Participation $participation
    ): Response {
        if (!$this->isCsrfTokenValid('participation_update_' . $participation->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $status = $request->request->getString('status', 'maybe');

        if (!in_array($status, ['yes', 'maybe', 'no'], true)) {
            throw new BadRequestHttpException('Unbekannter Teilnahmestatus.');
        }

        if (false === $participation->getRide()?->acceptsParticipation() && 'no' !== $status) {
            $this->addFlash('danger', 'Für diese Tour kannst du nicht zusagen.');

            return $this->redirectToRoute('criticalmass_user_participation_list');
        }

        /** @var EntityManagerInterface $em */
        $em = $registry->getManager();
        $em->wrapInTransaction(static function (EntityManagerInterface $em) use ($participation, $status): void {
            // Mit dem aktuellen Stand der Zeile, sonst blieben nach zwei gleichzeitigen
            // Aenderungen zwei Antworten gesetzt.
            $em->refresh($participation, LockMode::PESSIMISTIC_WRITE);

            $participation
                ->setGoingYes($status === 'yes')
                ->setGoingMaybe($status === 'maybe')
                ->setGoingNo($status === 'no');
        });

        $eventDispatcher->dispatch(new ParticipationUpdatedEvent($participation), ParticipationUpdatedEvent::NAME);

        return $this->redirectToRoute('criticalmass_user_participation_list');
    }

    #[IsGranted('delete', 'participation')]
    #[Route(
        '/profile/participation/{id}/delete',
        requirements: ['id' => '\d+'],
        name: 'criticalmass_user_participation_delete',
        methods: ['POST'],
        priority: 180
    )]
    public function deleteAction(
        Request $request,
        ManagerRegistry $registry,
        EventDispatcherInterface $eventDispatcher,
        Participation $participation
    ): Response {
        if (!$this->isCsrfTokenValid('participation_delete_' . $participation->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $registry->getManager()->remove($participation);
        $registry->getManager()->flush();

        $eventDispatcher->dispatch(new ParticipationDeletedEvent($participation), ParticipationDeletedEvent::NAME);

        return $this->redirectToRoute('criticalmass_user_participation_list');
    }
}
