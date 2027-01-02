<?php declare(strict_types=1);

namespace App\Controller\Profile;

use App\Controller\AbstractController;
use App\Entity\Participation;
use App\Entity\Photo;
use App\Entity\Track;
use App\Entity\User;
use App\Form\Type\UsernameType;
use App\Repository\UserRepository;
use App\Repository\WebauthnCredentialRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class ProfileManagementController extends AbstractController
{
    #[IsGranted('ROLE_USER')]
    #[Route(
        '/profile/',
        name: 'criticalmass_user_usermanagement',
        priority: 180
    )]
    #[Route(
        '/profile/',
        name: 'fos_user_profile_show',
        priority: 180
    )]
    public function manageAction(
        WebauthnCredentialRepository $credentialRepository,
        ?UserInterface $user = null
    ): Response {
        $participationCounter = $this->managerRegistry->getRepository(Participation::class)->countByUser($user);
        $trackCounter = $this->managerRegistry->getRepository(Track::class)->countByUser($user);
        $photoCounter = $this->managerRegistry->getRepository(Photo::class)->countByUser($user);

        return $this->render('ProfileManagement/manage.html.twig', [
            'participationCounter' => $participationCounter,
            'trackCounter' => $trackCounter,
            'photoCounter' => $photoCounter,
            'passkeyCounter' => $user instanceof User ? $credentialRepository->countForUser($user) : 0,
        ]);
    }

    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[Route(
        '/profile/username',
        name: 'criticalmass_user_usermanagement_editusername',
        priority: 180
    )]
    public function editUsernameAction(
        Request $request,
        #[CurrentUser] User $user,
        UserRepository $userRepository,
        EntityManagerInterface $entityManager,
        #[Target] RateLimiterFactoryInterface $usernameChangeLimiter,
    ): Response {
        $usernameForm = $this->createForm(UsernameType::class, $user, [
            'action' => $this->generateUrl('criticalmass_user_usermanagement_editusername')
        ]);

        if (!$request->isMethod(Request::METHOD_POST)) {
            return $this->renderUsernameForm($usernameForm);
        }

        // Vor dem Pruefen: Jeder Versuch vergleicht mit den Namen aller Konten.
        $retryAfter = $this->secondsUntilAccepted($usernameChangeLimiter);

        if (null !== $retryAfter) {
            $usernameForm->get('username')->addError(new FormError(self::MESSAGE_THROTTLED));

            return $this->renderUsernameForm($usernameForm, new Response(status: Response::HTTP_TOO_MANY_REQUESTS, headers: ['Retry-After' => $retryAfter]));
        }

        // Pruefen und Speichern unter einer Sperre, sonst bekaemen zwei Konten
        // gleichzeitig denselben Namen.
        $saved = $entityManager->getConnection()->transactional(static function () use ($usernameForm, $request, $userRepository, $entityManager): bool {
            $userRepository->lockUsernames();
            $usernameForm->handleRequest($request);

            if (!$usernameForm->isSubmitted() || !$usernameForm->isValid()) {
                return false;
            }

            $entityManager->flush();

            return true;
        });

        if ($saved) {
            $this->addFlash('success', sprintf('Dein neuer Benutzername wurde gespeichert. Du heißt jetzt %s!', $user->getUsername()));

            return $this->redirectToRoute('criticalmass_user_usermanagement');
        }

        // Der abgelehnte Name steht nur noch im Formular, nicht mehr am Konto.
        $response = $this->renderUsernameForm($usernameForm);
        $entityManager->refresh($user);

        return $response;
    }

    private function renderUsernameForm(FormInterface $usernameForm, ?Response $response = null): Response
    {
        return $this->render('ProfileManagement/edit_username.html.twig', [
            'usernameForm' => $usernameForm->createView(),
        ], $response);
    }
}
