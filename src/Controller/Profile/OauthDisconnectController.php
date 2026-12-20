<?php declare(strict_types=1);

namespace App\Controller\Profile;

use App\Controller\AbstractController;
use App\Entity\User;
use App\Repository\WebauthnCredentialRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Trennt ein Konto von Facebook oder Strava. Nur wer danach noch hineinkommt
 * (Anmeldelink an eine echte Adresse oder ein Passkey), darf trennen.
 */
#[IsGranted('ROLE_USER')]
class OauthDisconnectController extends AbstractController
{
    private const array NAMES = ['facebook' => 'Facebook', 'strava' => 'Strava'];

    #[Route(
        '/profile/connection/{service}/disconnect',
        name: 'criticalmass_user_oauth_disconnect',
        requirements: ['service' => 'facebook|strava'],
        methods: ['POST'],
        priority: 180,
    )]
    public function disconnectAction(
        Request $request,
        string $service,
        #[CurrentUser] User $user,
        WebauthnCredentialRepository $credentialRepository,
        EntityManagerInterface $entityManager,
    ): Response {
        if (!$this->isCsrfTokenValid('oauth_disconnect_'.$service, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        if (!$user->hasMailLogin() && 0 === $credentialRepository->countForUser($user)) {
            $this->addFlash('danger', 'Richte zuerst einen Passkey ein oder hinterlege eine E-Mail-Adresse, sonst kommst du nicht mehr in dein Konto.');

            return $this->redirectToRoute('criticalmass_user_usermanagement');
        }

        if ('facebook' === $service) {
            $user->setFacebookId(null)->setFacebookAccessToken(null);
        } else {
            $user->setStravaId(null)->setStravaAccessToken(null);
        }

        $entityManager->flush();

        $this->addFlash('success', sprintf('Die Verbindung zu %s ist getrennt.', self::NAMES[$service]));

        return $this->redirectToRoute('criticalmass_user_usermanagement');
    }
}
