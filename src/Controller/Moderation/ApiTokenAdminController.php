<?php declare(strict_types=1);

namespace App\Controller\Moderation;

use App\Controller\AbstractController;
use App\Criticalmass\ApiToken\ApiTokenMailer;
use App\Criticalmass\Util\PageNumber;
use App\Entity\ApiToken;
use App\Entity\User;
use App\Form\Type\ApiTokenDecisionType;
use App\Form\Type\ApiTokenRevokeType;
use App\Repository\ApiAccessLogRepository;
use App\Repository\ApiTokenRepository;
use Knp\Component\Pager\PaginatorInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Freigabe, Widerruf und Protokoll aller API-Tokens.
 */
#[IsGranted('ROLE_ADMIN')]
class ApiTokenAdminController extends AbstractController
{
    private const int LOG_PER_PAGE = 50;
    private const int TOKENS_PER_PAGE = 50;

    #[Route('/moderation/api-tokens', name: 'caldera_criticalmass_moderation_api_tokens', methods: ['GET'], priority: 120)]
    public function listAction(
        Request $request,
        ApiTokenRepository $apiTokenRepository,
        FormFactoryInterface $formFactory,
        PaginatorInterface $paginator,
    ): Response {
        $apiTokens = $paginator->paginate($apiTokenRepository->findForAdministrationQuery(), PageNumber::fromRequest($request), self::TOKENS_PER_PAGE);
        $decisionForms = [];
        $revokeForms = [];

        foreach ($apiTokens as $apiToken) {
            if (!$apiToken->isRevoked()) {
                $decisionForms[$apiToken->getId()] = $this->decisionForm($formFactory, $apiToken)->createView();
                $revokeForms[$apiToken->getId()] = $this->revokeForm($formFactory, $apiToken)->createView();
            }
        }

        return $this->render('ApiToken/admin.html.twig', [
            'apiTokens' => $apiTokens,
            'decisionForms' => $decisionForms,
            'revokeForms' => $revokeForms,
        ]);
    }

    #[Route('/moderation/api-tokens/{id}/decide', requirements: ['id' => '\d+'], name: 'caldera_criticalmass_moderation_api_token_decide', methods: ['POST'], priority: 120)]
    public function decideAction(
        Request $request,
        #[CurrentUser] User $administrator,
        #[MapEntity(id: 'id')] ApiToken $apiToken,
        FormFactoryInterface $formFactory,
        ApiTokenMailer $mailer,
    ): Response {
        $form = $this->decisionForm($formFactory, $apiToken);
        $form->handleRequest($request);

        if ($apiToken->isRevoked()) {
            $this->addFlash('danger', sprintf('Das API-Token „%s“ ist bereits widerrufen.', $apiToken->getName()));
        } elseif ($form->isSubmitted() && $form->isValid()) {
            $apiToken->decide($form->get('grantedScopes')->getData(), $administrator);
            $this->managerRegistry->getManager()->flush();
            $mailer->decided($apiToken);
            $this->addFlash('success', sprintf('Die Entscheidung zu „%s“ ist gespeichert.', $apiToken->getName()));
        } else {
            $this->addFlash('danger', 'Das Formular war abgelaufen. Bitte noch einmal versuchen.');
        }

        return $this->redirectToRoute('caldera_criticalmass_moderation_api_tokens');
    }

    #[Route('/moderation/api-tokens/{id}/revoke', requirements: ['id' => '\d+'], name: 'caldera_criticalmass_moderation_api_token_revoke', methods: ['POST'], priority: 120)]
    public function revokeAction(
        Request $request,
        #[MapEntity(id: 'id')] ApiToken $apiToken,
        FormFactoryInterface $formFactory,
    ): Response {
        $form = $this->revokeForm($formFactory, $apiToken);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $apiToken->revoke();
            $this->managerRegistry->getManager()->flush();
            $this->addFlash('success', sprintf('Das API-Token „%s“ ist widerrufen.', $apiToken->getName()));
        } else {
            $this->addFlash('danger', 'Das Formular war abgelaufen. Bitte noch einmal versuchen.');
        }

        return $this->redirectToRoute('caldera_criticalmass_moderation_api_tokens');
    }

    #[Route('/moderation/api-tokens/{id}', requirements: ['id' => '\d+'], name: 'caldera_criticalmass_moderation_api_token_log', methods: ['GET'], priority: 120)]
    public function logAction(
        Request $request,
        #[MapEntity(id: 'id')] ApiToken $apiToken,
        ApiAccessLogRepository $accessLogRepository,
        PaginatorInterface $paginator,
    ): Response {
        return $this->render('ApiToken/log.html.twig', [
            'apiToken' => $apiToken,
            'administration' => true,
            'pagination' => $paginator->paginate(
                $accessLogRepository->findForTokenQuery($apiToken),
                PageNumber::fromRequest($request),
                self::LOG_PER_PAGE,
            ),
        ]);
    }

    private function decisionForm(FormFactoryInterface $formFactory, ApiToken $apiToken): FormInterface
    {
        return $formFactory->createNamed(
            sprintf('api_token_decision_%d', $apiToken->getId()),
            ApiTokenDecisionType::class,
            ['grantedScopes' => $apiToken->getGrantedScopes()],
            [
                'action' => $this->generateUrl('caldera_criticalmass_moderation_api_token_decide', ['id' => $apiToken->getId()]),
                'requested_scopes' => $apiToken->getGrantableScopes(),
            ],
        );
    }

    private function revokeForm(FormFactoryInterface $formFactory, ApiToken $apiToken): FormInterface
    {
        return $formFactory->createNamed(sprintf('api_token_revoke_%d', $apiToken->getId()), ApiTokenRevokeType::class, null, [
            'action' => $this->generateUrl('caldera_criticalmass_moderation_api_token_revoke', ['id' => $apiToken->getId()]),
        ]);
    }
}
