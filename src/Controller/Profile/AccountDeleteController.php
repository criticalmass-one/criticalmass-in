<?php declare(strict_types=1);

namespace App\Controller\Profile;

use App\Controller\AbstractController;
use App\Criticalmass\Profile\AccountDeletion\AccountDeleter;
use App\Entity\User;
use App\Form\Type\AccountDeleteType;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Das eigene Konto loeschen (#1711), nur mit frischer Anmeldung. Wer ueber ein
 * Remember-me-Cookie kommt, meldet sich beim Oeffnen der Seite erst neu an und landet
 * danach wieder hier.
 */
#[IsGranted('IS_AUTHENTICATED_FULLY')]
class AccountDeleteController extends AbstractController
{
    #[Route('/profile/delete', name: 'criticalmass_user_account_delete', methods: ['GET', 'POST'], priority: 180)]
    public function deleteAction(Request $request, #[CurrentUser] User $user, AccountDeleter $accountDeleter, Security $security): Response
    {
        $form = $this->createForm(AccountDeleteType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            // Dateien werden erst nach dem Commit geloescht; ein geschlossener Tab darf
            // das nicht abbrechen, eine grosse Fotosammlung auch nicht.
            ignore_user_abort(true);

            if (0 < (int) ini_get('max_execution_time')) {
                set_time_limit(600);
            }

            $accountDeleter->delete($user);

            // Beendet die Sitzung und das Remember-me-Cookie. Das Token des Formulars
            // hat die Anfrage schon geprueft.
            $security->logout(false);

            $this->addFlash('success', 'Dein Konto ist gelöscht.');

            return $this->redirectToRoute('caldera_criticalmass_frontpage');
        }

        return $this->render('ProfileManagement/delete.html.twig', ['deleteForm' => $form]);
    }
}
