<?php declare(strict_types=1);

namespace App\Controller\Profile;

use App\Controller\AbstractController;
use App\Entity\User;
use App\Form\Type\UserProfilePhotoRemoveType;
use App\Form\Type\UserProfilePhotoType;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Vich\UploaderBundle\Handler\UploadHandlerInterface;

class ProfilePhotoController extends AbstractController
{
    #[IsGranted('ROLE_USER')]
    #[Route(
        '/profile/profilephoto',
        name: 'criticalmass_user_profile_photo',
        priority: 180
    )]
    public function uploadAction(Request $request, ManagerRegistry $managerRegistry, #[Target] RateLimiterFactoryInterface $uploadLimiter, FormFactoryInterface $formFactory, ?UserInterface $user = null): Response
    {
        $profileUser = $managerRegistry->getRepository(User::class)->find($user->getId());

        $form = $this->createForm(UserProfilePhotoType::class, $profileUser);
        $form->add('submit', SubmitType::class);

        if ($request->isMethod(Request::METHOD_POST)) {
            // Derselbe Begrenzer wie die anderen Bild-Uploads (Fund F35).
            if (!$uploadLimiter->create('user-' . $profileUser->getId())->consume()->isAccepted()) {
                $this->addFlash('danger', 'Zu viele Uploads in kurzer Zeit. Bitte warte einen Moment.');

                $response = $this->uploadGetAction($request, $form, $formFactory);
                $response->setStatusCode(Response::HTTP_TOO_MANY_REQUESTS);

                return $response;
            }

            return $this->uploadPostAction($request, $form, $formFactory);
        }

        return $this->uploadGetAction($request, $form, $formFactory);
    }

    protected function uploadGetAction(Request $request, FormInterface $form, FormFactoryInterface $formFactory): Response
    {
        return $this->render('ProfilePhoto/upload.html.twig', [
            'profilePhotoForm' => $form->createView(),
            'removeForm' => $this->removeForm($formFactory)->createView(),
        ]);
    }

    public function uploadPostAction(Request $request, FormInterface $form, FormFactoryInterface $formFactory): Response
    {
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var User $profileUser */
            $profileUser = $form->getData();

            $profileUser->setOwnProfilePhoto(true);

            $this->managerRegistry->getManager()->flush();
        }

        // Eine Datei am eingeloggten User laesst sich nicht in die Sitzung schreiben,
        // auch nicht eine abgelehnte.
        $form->getData()->setImageFile(null);

        return $this->uploadGetAction($request, $form, $formFactory);
    }

    #[IsGranted('ROLE_USER')]
    #[Route(
        '/profile/profilephoto/remove',
        name: 'criticalmass_user_profile_photo_remove',
        methods: ['POST'],
        priority: 180
    )]
    public function removeAction(Request $request, UploadHandlerInterface $uploadHandler, FormFactoryInterface $formFactory, #[CurrentUser] User $user): Response
    {
        // Ausdruecklich abgesendet: Ein Formular ohne Namensraum gilt handleRequest() nur
        // als abgeschickt, wenn der Knopf mitreist.
        $form = $this->removeForm($formFactory);
        $form->submit($request->request->all());

        if (!$form->isValid()) {
            $this->addFlash('danger', 'Das Formular war abgelaufen. Bitte noch einmal versuchen.');

            return $this->redirectToRoute('criticalmass_user_profile_photo');
        }

        // Loescht die Datei und leert Name, Groesse und Typ; die Bildfassungen raeumt
        // der ReplacedImageListener nach dem Flush weg.
        $uploadHandler->remove($user, 'imageFile');
        $user->setOwnProfilePhoto(false);

        $this->managerRegistry->getManager()->flush();

        $this->addFlash('success', 'Dein Profilfoto ist entfernt.');

        return $this->redirectToRoute('criticalmass_user_profile_photo');
    }

    private function removeForm(FormFactoryInterface $formFactory): FormInterface
    {
        return $formFactory->createNamed('', UserProfilePhotoRemoveType::class, null, [
            'action' => $this->generateUrl('criticalmass_user_profile_photo_remove'),
        ]);
    }
}
