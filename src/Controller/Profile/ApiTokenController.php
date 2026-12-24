<?php declare(strict_types=1);

namespace App\Controller\Profile;

use App\Controller\AbstractController;
use App\Criticalmass\ApiToken\ApiTokenMailer;
use App\Criticalmass\Util\PageNumber;
use App\Entity\ApiToken;
use App\Entity\User;
use App\Form\Type\ApiTokenRevokeType;
use App\Form\Type\ApiTokenType;
use App\Repository\ApiAccessLogRepository;
use App\Repository\ApiTokenRepository;
use Knp\Component\Pager\PaginatorInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Die API-Tokens des eigenen Kontos.
 */
#[IsGranted('ROLE_USER')]
class ApiTokenController extends AbstractController
{
    private const int TOKENS_PER_PAGE = 50;
    private const int LOG_PER_PAGE = 50;
    private const string SESSION_KEY = 'api_token_plain';

    #[Route('/profile/api-tokens', name: 'criticalmass_user_profile_api_token_list', methods: ['GET', 'POST'], priority: 180)]
    public function listAction(
        Request $request,
        #[CurrentUser] User $user,
        ApiTokenRepository $apiTokenRepository,
        FormFactoryInterface $formFactory,
        ApiTokenMailer $mailer,
        PaginatorInterface $paginator,
        #[Target] RateLimiterFactoryInterface $apiTokenRequestLimiter,
        #[Target] RateLimiterFactoryInterface $apiTokenRequestMailLimiter,
    ): Response {
        // Hier entstehen Tokens (dauerhafter API-Zugang): nur mit frischer Anmeldung.
        // Ansehen und widerrufen geht auch mit Remember-me.
        if ($request->isMethod('POST')) {
            $this->denyAccessUnlessGranted('IS_AUTHENTICATED_FULLY');
        }

        $fresh = $this->isGranted('IS_AUTHENTICATED_FULLY');

        $apiToken = new ApiToken($user);
        $form = $this->createForm(ApiTokenType::class, $apiToken);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()
            && !$apiTokenRequestLimiter->create((string) $user->getId())->consume()->isAccepted()) {
            $this->addFlash('danger', 'Du hast heute schon einige API-Tokens beantragt. Bitte versuche es morgen noch einmal.');

            return $this->redirectToRoute('criticalmass_user_profile_api_token_list');
        }

        if ($form->isSubmitted() && $form->isValid()) {
            $plainToken = $apiToken->generate();

            $manager = $this->managerRegistry->getManager();
            $manager->persist($apiToken);
            $manager->flush();

            // Je Konto hoechstens eine Mail am Tag und ueber alle Konten hoechstens
            // api_token_request_mail; offene Antraege stehen ohnehin gesammelt in der Liste.
            if (1 === $apiTokenRepository->countRecentRequests($user)
                && $apiTokenRequestMailLimiter->create('all')->consume()->isAccepted()) {
                $mailer->requested($apiToken);
            }

            // Nur bis zum naechsten Seitenaufruf, damit der Klartext genau einmal zu sehen ist.
            $request->getSession()->set(self::SESSION_KEY, $plainToken);

            return $this->redirectToRoute('criticalmass_user_profile_api_token_list');
        }

        $apiTokens = $paginator->paginate($apiTokenRepository->findForUserQuery($user), PageNumber::fromRequest($request), self::TOKENS_PER_PAGE);
        $revokeForms = [];

        foreach ($apiTokens as $existing) {
            if (!$existing->isRevoked()) {
                $revokeForms[$existing->getId()] = $this->revokeForm($formFactory, $existing)->createView();
            }
        }

        $response = $this->render('ApiToken/list.html.twig', [
            'form' => $fresh ? $form->createView() : null,
            'apiTokens' => $apiTokens,
            'revokeForms' => $revokeForms,
            'plainToken' => $request->getSession()->remove(self::SESSION_KEY),
        ], new Response(null, $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    #[Route('/profile/api-tokens/{id}/revoke', requirements: ['id' => '\d+'], name: 'criticalmass_user_profile_api_token_revoke', methods: ['POST'], priority: 180)]
    public function revokeAction(
        Request $request,
        #[CurrentUser] User $user,
        #[MapEntity(id: 'id')] ApiToken $apiToken,
        FormFactoryInterface $formFactory,
    ): Response {
        $this->denyForeignToken($apiToken, $user);

        $form = $this->revokeForm($formFactory, $apiToken);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $apiToken->revoke();
            $this->managerRegistry->getManager()->flush();
            $this->addFlash('success', sprintf('Das API-Token „%s“ ist widerrufen.', $apiToken->getName()));
        } else {
            $this->addFlash('danger', 'Das Formular war abgelaufen. Bitte noch einmal versuchen.');
        }

        return $this->redirectToRoute('criticalmass_user_profile_api_token_list');
    }

    #[Route('/profile/api-tokens/{id}', requirements: ['id' => '\d+'], name: 'criticalmass_user_profile_api_token_log', methods: ['GET'], priority: 180)]
    public function logAction(
        Request $request,
        #[CurrentUser] User $user,
        #[MapEntity(id: 'id')] ApiToken $apiToken,
        ApiAccessLogRepository $accessLogRepository,
        PaginatorInterface $paginator,
    ): Response {
        $this->denyForeignToken($apiToken, $user);

        return $this->render('ApiToken/log.html.twig', [
            'apiToken' => $apiToken,
            'administration' => false,
            'pagination' => $paginator->paginate(
                $accessLogRepository->findForTokenQuery($apiToken),
                PageNumber::fromRequest($request),
                self::LOG_PER_PAGE,
            ),
        ]);
    }

    private function denyForeignToken(ApiToken $apiToken, User $user): void
    {
        if ($apiToken->getUser()->getId() !== $user->getId()) {
            throw $this->createNotFoundException();
        }
    }

    private function revokeForm(FormFactoryInterface $formFactory, ApiToken $apiToken): FormInterface
    {
        return $formFactory->createNamed(sprintf('api_token_revoke_%d', $apiToken->getId()), ApiTokenRevokeType::class, null, [
            'action' => $this->generateUrl('criticalmass_user_profile_api_token_revoke', ['id' => $apiToken->getId()]),
        ]);
    }
}
