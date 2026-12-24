<?php declare(strict_types=1);

namespace App\Controller\Profile;

use App\Controller\AbstractController;
use App\Entity\User;
use App\Security\Session\OtherDevicesSignOut;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Beendet alle Sitzungen und Remember-me-Cookies des Kontos ausser der eigenen,
 * etwa nach einem verlorenen Geraet. Nur mit frischer Anmeldung.
 */
#[IsGranted('IS_AUTHENTICATED_FULLY')]
class SignOutOtherDevicesController extends AbstractController
{
    #[Route('/profile/sign-out-other-devices', name: 'criticalmass_user_sign_out_other_devices', methods: ['POST'], priority: 180)]
    public function signOutAction(
        Request $request,
        #[CurrentUser] User $user,
        OtherDevicesSignOut $otherDevicesSignOut,
    ): Response {
        if (!$this->isCsrfTokenValid('sign_out_other_devices', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $otherDevicesSignOut->signOut($user, $request);

        $this->addFlash('success', 'Du bist jetzt auf allen anderen Geräten abgemeldet.');

        return $this->redirectToRoute('criticalmass_user_usermanagement');
    }
}
