<?php declare(strict_types=1);

namespace App\Controller\SocialNetwork;

use App\Controller\AbstractController;
use App\Criticalmass\Router\ObjectRouterInterface;
use App\Criticalmass\SocialNetwork\FeedsApi\FeedsApiClientInterface;
use App\Criticalmass\SocialNetwork\Helper\SocialNetworkHelper;
use App\Criticalmass\SocialNetwork\Helper\SocialNetworkHelperInterface;
use App\Criticalmass\Util\ClassUtil;
use App\Entity\SocialNetworkProfile;
use App\Form\Type\SocialNetworkProfileEditType;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class SocialNetworkManagementController extends AbstractController
{
    #[IsGranted('ROLE_USER')]
    #[IsGranted('edit', 'socialNetworkProfile')]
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
        SocialNetworkHelperInterface $socialNetworkHelper
    ): Response {
        $form = $this->createForm(
            SocialNetworkProfileEditType::class,
            $socialNetworkProfile
        );

        if (Request::METHOD_POST === $request->getMethod()) {
            return $this->editPostAction($request, $form, $objectRouter, $socialNetworkHelper);
        }

        return $this->editGetAction($request, $form, $objectRouter, $socialNetworkHelper);
    }

    protected function editPostAction(
        Request $request,
        FormInterface $form,
        ObjectRouterInterface $objectRouter,
        SocialNetworkHelperInterface $socialNetworkHelper
    ): Response {
        $form->handleRequest($request);

        if (!$form->isSubmitted() || !$form->isValid()) {
            return $this->editGetAction($request, $form, $objectRouter, $socialNetworkHelper);
        }

        /** @var SocialNetworkProfile $socialNetworkProfile */
        $socialNetworkProfile = $form->getData();

        $this->managerRegistry->getManager()->persist($socialNetworkProfile);
        $this->managerRegistry->getManager()->flush();

        $request->getSession()->getFlashBag()->add('success', 'Deine Änderungen wurden gespeichert.');

        return $this->redirect($socialNetworkHelper->getRouteName(
            $socialNetworkHelper->getProfileAble($socialNetworkProfile),
            'list'
        ));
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
    #[IsGranted('disable', 'socialNetworkProfile')]
    #[Route(
        '/socialnetwork/{id}/disable',
        requirements: ['id' => '\d+'],
        name: 'criticalmass_socialnetwork_disable',
        methods: ['POST'],
        priority: 80
    )]
    public function disableAction(
        Request $request,
        EntityManagerInterface $entityManager,
        SocialNetworkProfile $socialNetworkProfile,
        SocialNetworkHelper $socialNetworkHelper,
        FeedsApiClientInterface $feedsApiClient,
        LoggerInterface $logger,
    ): Response {
        if (!$this->isCsrfTokenValid('socialnetwork_disable_' . $socialNetworkProfile->getId(), $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        if ($socialNetworkProfile->getFeedsProfileId()) {
            try {
                $feedsApiClient->deleteProfile($socialNetworkProfile->getFeedsProfileId());
            } catch (\Exception $e) {
                $logger->error('Failed to delete profile from Feeds API: ' . $e->getMessage());
            }
        }

        $socialNetworkProfile->setEnabled(false);
        $socialNetworkProfile->setFeedsProfileId(null);

        $entityManager->flush();

        return $this->redirect(
            $socialNetworkHelper->getRouteName(
                $socialNetworkHelper->getProfileAble($socialNetworkProfile),
                'list'
            )
        );
    }
}
