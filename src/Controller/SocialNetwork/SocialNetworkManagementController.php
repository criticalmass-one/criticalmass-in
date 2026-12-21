<?php declare(strict_types=1);

namespace App\Controller\SocialNetwork;

use App\Controller\AbstractController;
use App\Criticalmass\Router\ObjectRouterInterface;
use App\Criticalmass\SocialNetwork\FeedsApi\FeedsApiClientInterface;
use App\Criticalmass\SocialNetwork\Helper\SocialNetworkHelper;
use App\Criticalmass\SocialNetwork\Helper\SocialNetworkHelperInterface;
use App\Criticalmass\Util\ClassUtil;
use App\Entity\SocialNetworkProfile;
use App\Entity\User;
use App\Form\Type\SocialNetworkProfileEditType;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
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
        FeedsApiClientInterface $feedsApiClient,
        LoggerInterface $logger,
        #[Target] RateLimiterFactoryInterface $socialnetworkChangeLimiter,
    ): Response {
        $form = $this->createForm(
            SocialNetworkProfileEditType::class,
            $socialNetworkProfile
        );

        if (Request::METHOD_POST === $request->getMethod()) {
            $before = [$socialNetworkProfile->getIdentifier(), $socialNetworkProfile->getNetwork()];

            return $this->editPostAction($request, $form, $objectRouter, $socialNetworkHelper, $feedsApiClient, $logger, $socialnetworkChangeLimiter, $before);
        }

        return $this->editGetAction($request, $form, $objectRouter, $socialNetworkHelper);
    }

    /**
     * @param array{?string, ?string} $before Kennung und Netzwerk vor dem Absenden
     */
    protected function editPostAction(
        Request $request,
        FormInterface $form,
        ObjectRouterInterface $objectRouter,
        SocialNetworkHelperInterface $socialNetworkHelper,
        FeedsApiClientInterface $feedsApiClient,
        LoggerInterface $logger,
        RateLimiterFactoryInterface $socialnetworkChangeLimiter,
        array $before,
    ): Response {
        $form->handleRequest($request);

        if (!$form->isSubmitted() || !$form->isValid()) {
            return $this->editGetAction($request, $form, $objectRouter, $socialNetworkHelper);
        }

        /** @var SocialNetworkProfile $socialNetworkProfile */
        $socialNetworkProfile = $form->getData();

        if (!$this->consumeChange($socialnetworkChangeLimiter)) {
            $this->managerRegistry->getManager()->refresh($socialNetworkProfile);

            return $this->redirect($socialNetworkHelper->getRouteName(
                $socialNetworkHelper->getProfileAble($socialNetworkProfile),
                'list'
            ));
        }

        // Bei feeds haengt der Abruf an der Kennung. Wird sie oder das Netzwerk
        // geaendert, wird das alte feeds-Profil geloest und das neue sofort
        // angemeldet, sonst zeigte die Stadt weiter die Beitraege der alten Adresse.
        // Schlaegt die neue Anmeldung fehl, holt migrate-to-feeds sie nach.
        $changed = [$socialNetworkProfile->getIdentifier(), $socialNetworkProfile->getNetwork()] !== $before;

        if ($changed && $socialNetworkProfile->isEnabled()) {
            $this->reregisterAtFeeds($socialNetworkProfile, $feedsApiClient, $logger);
        }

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
        #[Target] RateLimiterFactoryInterface $socialnetworkChangeLimiter,
    ): Response {
        if (!$this->isCsrfTokenValid('socialnetwork_disable_' . $socialNetworkProfile->getId(), $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        if (!$this->consumeChange($socialnetworkChangeLimiter)) {
            return $this->redirect(
                $socialNetworkHelper->getRouteName(
                    $socialNetworkHelper->getProfileAble($socialNetworkProfile),
                    'list'
                )
            );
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

    /**
     * Aendern und Abschalten darf jedes angemeldete Konto (Wiki-Prinzip, F10
     * teilweise zurueckgenommen). Die Drossel socialnetwork_change je Konto
     * daempft nur das massenhafte Umbiegen oder Abschalten; die Administration
     * ist ausgenommen.
     */
    private function consumeChange(RateLimiterFactoryInterface $socialnetworkChangeLimiter): bool
    {
        $user = $this->getUser();

        if ($this->isGranted('ROLE_ADMIN') || !$user instanceof User) {
            return true;
        }

        if ($socialnetworkChangeLimiter->create('user-' . $user->getId())->consume()->isAccepted()) {
            return true;
        }

        $this->addFlash('danger', 'Du hast heute schon sehr viele Profile geändert. Morgen geht es wieder.');

        return false;
    }

    private function reregisterAtFeeds(
        SocialNetworkProfile $socialNetworkProfile,
        FeedsApiClientInterface $feedsApiClient,
        LoggerInterface $logger,
    ): void {
        if (null !== $socialNetworkProfile->getFeedsProfileId()) {
            try {
                $feedsApiClient->deleteProfile($socialNetworkProfile->getFeedsProfileId());
            } catch (\Exception $e) {
                $logger->error('Failed to delete profile from Feeds API: ' . $e->getMessage());
            }

            $socialNetworkProfile->setFeedsProfileId(null);
        }

        try {
            $feedsProfile = $feedsApiClient->createProfile(
                (string) $socialNetworkProfile->getIdentifier(),
                (string) $socialNetworkProfile->getNetwork(),
            );

            $socialNetworkProfile->setFeedsProfileId($feedsProfile->getId());
        } catch (\Exception $e) {
            $logger->error('Failed to create profile in Feeds API: ' . $e->getMessage());
        }
    }
}
