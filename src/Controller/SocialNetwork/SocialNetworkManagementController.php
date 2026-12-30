<?php declare(strict_types=1);

namespace App\Controller\SocialNetwork;

use App\Controller\AbstractController;
use App\Criticalmass\Router\ObjectRouterInterface;
use App\Criticalmass\SocialNetwork\Helper\SocialNetworkHelper;
use App\Criticalmass\SocialNetwork\Helper\SocialNetworkHelperInterface;
use App\Criticalmass\SocialNetwork\ProfileWriteException;
use App\Criticalmass\SocialNetwork\ProfileWriter;
use App\Criticalmass\Util\ClassUtil;
use App\Entity\SocialNetworkProfile;
use App\Entity\User;
use App\Form\Type\SocialNetworkProfileEditType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class SocialNetworkManagementController extends AbstractController
{
    #[IsGranted('ROLE_USER')]
    #[Route(
        '/socialnetwork/{id}/edit',
        requirements: ['id' => '\d+'],
        name: 'criticalmass_socialnetwork_edit',
        priority: 80
    )]
    public function editAction(
        Request $request,
        SocialNetworkProfile $socialNetworkProfile,
        ObjectRouterInterface $objectRouter,
        SocialNetworkHelperInterface $socialNetworkHelper,
        ProfileWriter $profileWriter,
    ): Response {
        if (!$profileWriter->mayChange($socialNetworkProfile, $this->account())) {
            throw $this->createAccessDeniedException();
        }

        if (Request::METHOD_POST !== $request->getMethod()) {
            $form = $this->createForm(SocialNetworkProfileEditType::class, $socialNetworkProfile);

            return $this->editGetAction($request, $form, $objectRouter, $socialNetworkHelper);
        }

        $form = null;

        try {
            $saved = $profileWriter->update($socialNetworkProfile, $this->account(), function () use ($request, $socialNetworkProfile, &$form): bool {
                $form = $this->createForm(SocialNetworkProfileEditType::class, $socialNetworkProfile);
                $form->handleRequest($request);

                return $form->isSubmitted() && $form->isValid();
            });
        } catch (ProfileWriteException $exception) {
            $this->addFlash('danger', $exception->getMessage());

            return $this->redirectToList($socialNetworkHelper, $socialNetworkProfile);
        }

        if (!$saved && $form instanceof FormInterface) {
            return $this->editGetAction($request, $form, $objectRouter, $socialNetworkHelper);
        }

        $this->addFlash('success', 'Deine Änderungen wurden gespeichert.');

        return $this->redirectToList($socialNetworkHelper, $socialNetworkProfile);
    }

    protected function editGetAction(
        Request $request,
        FormInterface $form,
        ObjectRouterInterface $objectRouter,
        SocialNetworkHelperInterface $socialNetworkHelper
    ): Response {
        $socialNetworkProfile = $form->getData();

        return $this->render('SocialNetwork/edit.html.twig', [
            'form' => $form->createView(),
            'profileAbleType' => ClassUtil::getLowercaseShortname(
                $socialNetworkHelper->getProfileAble($socialNetworkProfile)
            ),
            'profileAble' => $socialNetworkHelper->getProfileAble($socialNetworkProfile),
        ]);
    }

    #[IsGranted('ROLE_USER')]
    #[Route(
        '/socialnetwork/{id}/disable',
        requirements: ['id' => '\d+'],
        name: 'criticalmass_socialnetwork_disable',
        methods: ['POST'],
        priority: 80
    )]
    public function disableAction(
        Request $request,
        SocialNetworkProfile $socialNetworkProfile,
        SocialNetworkHelper $socialNetworkHelper,
        ProfileWriter $profileWriter,
    ): Response {
        if (!$profileWriter->mayChange($socialNetworkProfile, $this->account())) {
            throw $this->createAccessDeniedException();
        }

        if (!$this->isCsrfTokenValid('socialnetwork_disable_' . $socialNetworkProfile->getId(), $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        try {
            $profileWriter->disable($socialNetworkProfile, $this->account());
        } catch (ProfileWriteException $exception) {
            $this->addFlash('danger', $exception->getMessage());
        }

        return $this->redirectToList($socialNetworkHelper, $socialNetworkProfile);
    }

    private function redirectToList(SocialNetworkHelperInterface $socialNetworkHelper, SocialNetworkProfile $socialNetworkProfile): Response
    {
        return $this->redirect($socialNetworkHelper->getRouteName(
            $socialNetworkHelper->getProfileAble($socialNetworkProfile),
            'list'
        ));
    }

    private function account(): ?User
    {
        $user = $this->getUser();

        return $user instanceof User ? $user : null;
    }
}
