<?php declare(strict_types=1);

namespace App\Controller\Profile;

use App\Controller\AbstractController;
use App\Criticalmass\EmailChange\EmailChanger;
use App\Criticalmass\Mail\EmailNormalizer;
use App\Entity\User;
use App\Form\Type\ConfirmEmailType;
use App\Form\Type\UserEmailType;
use App\Security\Session\OtherDevicesSignOut;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Die Adresse ist der Zugang zum Konto (Anmeldelink). Eine neue beantragen nur mit
 * frischer Anmeldung, ein Remember-me-Cookie allein genuegt nicht.
 */
#[IsGranted('ROLE_USER')]
class EmailChangeController extends AbstractController
{
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[Route('/profile/email', name: 'criticalmass_user_usermanagement_editemail', methods: ['GET', 'POST'], priority: 180)]
    public function editAction(
        Request $request,
        #[CurrentUser] User $user,
        EmailChanger $emailChanger,
        #[Target] RateLimiterFactoryInterface $emailChangeLimiter,
        #[Target] RateLimiterFactoryInterface $emailChangeDailyLimiter,
    ): Response {
        // Bewusst nicht an den User gebunden: Der angemeldete Nutzer traegt seine
        // Adresse als Kennung in der Sitzung, auch eine abgelehnte landete dort.
        $form = $this->createForm(UserEmailType::class, ['email' => $user->getEmail()]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $newEmail = $form->get('email')->getData();
            $accountKey = 'user-'.$user->getId();
            $addressKey = 'email-'.hash('sha256', EmailNormalizer::limiterKey((string) $newEmail));

            if ($newEmail === $user->getEmail()) {
                $form->get('email')->addError(new FormError('Das ist schon deine E-Mail-Adresse.'));
            } elseif (
                !$emailChangeLimiter->create($accountKey)->consume()->isAccepted()
                || !$emailChangeDailyLimiter->create($accountKey)->consume()->isAccepted()
                || !$emailChangeLimiter->create($addressKey)->consume()->isAccepted()
                || !$emailChangeDailyLimiter->create($addressKey)->consume()->isAccepted()
            ) {
                $form->get('email')->addError(new FormError('Zu viele Versuche. Bitte versuche es später erneut.'));
            } else {
                $emailChanger->request($user, $newEmail);

                $this->addFlash('success', sprintf('Wir haben eine E-Mail an %s geschickt. Deine Adresse ändert sich erst, wenn du den Link darin bestätigst.', $newEmail));

                return $this->redirectToRoute('criticalmass_user_usermanagement');
            }
        }

        return $this->render('ProfileManagement/edit_email.html.twig', [
            'userEmailForm' => $form,
        ]);
    }

    /**
     * Bestaetigen geht auch mit Remember-me: Die Sicherheit steckt im Token aus der
     * Mail an die neue Adresse, beantragt wurde mit frischer Anmeldung. Verlangte
     * man hier eine, landete ein Konto ohne Adresse beim Anmeldelink an die neue
     * Adresse in einem neuen, leeren Konto, und der Link passte nicht mehr.
     */
    #[Route('/profile/email/confirm/{token}', name: 'criticalmass_user_usermanagement_confirmemail', requirements: ['token' => '[0-9a-f]{64}'], methods: ['GET', 'POST'], priority: 180)]
    public function confirmAction(
        Request $request,
        #[CurrentUser] User $user,
        EmailChanger $emailChanger,
        OtherDevicesSignOut $otherDevicesSignOut,
        string $token,
    ): Response {
        $pending = $emailChanger->find($user, $token);

        $form = $this->createForm(ConfirmEmailType::class);
        $form->handleRequest($request);

        if (null !== $pending && $form->isSubmitted() && $form->isValid() && $emailChanger->confirm($user, $token)) {
            // Alte Remember-me-Cookies und Sitzungen anderer Geraete enden.
            $otherDevicesSignOut->signOut($user, $request);
            $this->addFlash('success', sprintf('Deine neue E-Mail-Adresse ist %s.', $pending->newEmail));

            return $this->redirectToRoute('criticalmass_user_usermanagement');
        }

        if (null === $pending || ($form->isSubmitted() && $form->isValid())) {
            $this->addFlash('danger', 'Dieser Link ist abgelaufen oder gehört zu einem anderen Konto.');

            return $this->redirectToRoute('criticalmass_user_usermanagement');
        }

        return $this->render('ProfileManagement/confirm_email.html.twig', [
            'confirmEmailForm' => $form,
            'newEmail' => $pending->newEmail,
        ]);
    }
}
