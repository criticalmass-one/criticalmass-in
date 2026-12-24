<?php declare(strict_types=1);

namespace App\Controller\SocialNetwork;

use App\Controller\AbstractController;
use App\Criticalmass\Router\ObjectRouterInterface;
use App\Criticalmass\SocialNetwork\FeedsApi\FeedsApiClientInterface;
use App\Criticalmass\SocialNetwork\FeedsApi\FeedsProfileReleaser;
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
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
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
        FeedsProfileReleaser $feedsProfileReleaser,
        LoggerInterface $logger,
        LockFactory $lockFactory,
        #[Target] RateLimiterFactoryInterface $socialnetworkChangeLimiter,
    ): Response {
        if (Request::METHOD_POST !== $request->getMethod()) {
            $form = $this->createForm(SocialNetworkProfileEditType::class, $socialNetworkProfile);

            return $this->editGetAction($request, $form, $objectRouter, $socialNetworkHelper);
        }

        $lock = $this->lockProfile($lockFactory, $socialNetworkProfile);

        if (null === $lock) {
            return $this->redirectToList($socialNetworkHelper, $socialNetworkProfile);
        }

        try {
            // Erst unter der Sperre den Stand lesen: Eine parallele Aenderung kann
            // die Feeds-ID inzwischen ersetzt haben.
            $this->managerRegistry->getManager()->refresh($socialNetworkProfile);
            $before = [$socialNetworkProfile->getIdentifier(), $socialNetworkProfile->getNetwork()];

            $form = $this->createForm(SocialNetworkProfileEditType::class, $socialNetworkProfile);

            return $this->editPostAction($request, $form, $objectRouter, $socialNetworkHelper, $feedsApiClient, $feedsProfileReleaser, $logger, $socialnetworkChangeLimiter, $before);
        } finally {
            $lock->release();
        }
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
        FeedsProfileReleaser $feedsProfileReleaser,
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

        // Bei feeds haengt der Abruf an der Kennung. Wird sie oder das Netzwerk
        // geaendert, wird die neue Kennung sofort angemeldet und das alte
        // feeds-Profil geloest, sonst zeigte die Stadt weiter die Beitraege der
        // alten Adresse. Ein Speichern ohne Aenderung beruehrt feeds nicht und
        // zaehlt auch nicht gegen die Drossel.
        $changed = [$socialNetworkProfile->getIdentifier(), $socialNetworkProfile->getNetwork()] !== $before;

        if ($changed && !$this->consumeChange($socialnetworkChangeLimiter)) {
            $this->managerRegistry->getManager()->refresh($socialNetworkProfile);

            return $this->redirectToList($socialNetworkHelper, $socialNetworkProfile);
        }

        if ($changed && $socialNetworkProfile->isEnabled()) {
            $this->reregisterAtFeeds($socialNetworkProfile, $feedsApiClient, $feedsProfileReleaser, $logger, $before);
        }

        $this->managerRegistry->getManager()->persist($socialNetworkProfile);
        $this->managerRegistry->getManager()->flush();

        $request->getSession()->getFlashBag()->add('success', 'Deine Änderungen wurden gespeichert.');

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
        EntityManagerInterface $entityManager,
        SocialNetworkProfile $socialNetworkProfile,
        SocialNetworkHelper $socialNetworkHelper,
        FeedsProfileReleaser $feedsProfileReleaser,
        LockFactory $lockFactory,
        #[Target] RateLimiterFactoryInterface $socialnetworkChangeLimiter,
    ): Response {
        if (!$this->isCsrfTokenValid('socialnetwork_disable_' . $socialNetworkProfile->getId(), $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $lock = $this->lockProfile($lockFactory, $socialNetworkProfile);

        if (null === $lock) {
            return $this->redirectToList($socialNetworkHelper, $socialNetworkProfile);
        }

        try {
            $entityManager->refresh($socialNetworkProfile);

            if (!$socialNetworkProfile->isEnabled()) {
                return $this->redirectToList($socialNetworkHelper, $socialNetworkProfile);
            }

            if (!$this->consumeChange($socialnetworkChangeLimiter)) {
                return $this->redirectToList($socialNetworkHelper, $socialNetworkProfile);
            }

            $feedsProfileReleaser->disable($socialNetworkProfile);
            $entityManager->flush();
        } finally {
            $lock->release();
        }

        return $this->redirectToList($socialNetworkHelper, $socialNetworkProfile);
    }

    /**
     * Aenderungen an einem Profil laufen nacheinander. Zwei gleichzeitige
     * Aenderungen lasen sonst dieselbe Feeds-ID, meldeten je eine neue Kennung an
     * und liessen die des Verlierers bei feeds verwaist weiterlaufen. Wer die
     * Sperre nicht bekommt, wird ohne Wirkung zurueckgeschickt.
     */
    private function lockProfile(LockFactory $lockFactory, SocialNetworkProfile $socialNetworkProfile): ?SharedLockInterface
    {
        $lock = $lockFactory->createLock('socialnetwork_profile_' . $socialNetworkProfile->getId(), 30.0);

        if ($lock->acquire(false)) {
            return $lock;
        }

        $this->addFlash('danger', 'Das Profil wird gerade von jemand anderem geändert. Bitte versuche es gleich noch einmal.');

        return null;
    }

    private function redirectToList(SocialNetworkHelperInterface $socialNetworkHelper, SocialNetworkProfile $socialNetworkProfile): Response
    {
        return $this->redirect($socialNetworkHelper->getRouteName(
            $socialNetworkHelper->getProfileAble($socialNetworkProfile),
            'list'
        ));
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

    /**
     * @param array{?string, ?string} $before Kennung und Netzwerk vor der Aenderung
     */
    private function reregisterAtFeeds(
        SocialNetworkProfile $socialNetworkProfile,
        FeedsApiClientInterface $feedsApiClient,
        FeedsProfileReleaser $feedsProfileReleaser,
        LoggerInterface $logger,
        array $before,
    ): void {
        $oldFeedsProfileId = $socialNetworkProfile->getFeedsProfileId();
        $newFeedsProfileId = null;

        // Erst die neue Kennung anmelden, dann die alte loesen. Scheitert die
        // Anmeldung, bleibt die Feeds-ID leer und migrate-to-feeds holt sie nach;
        // die alte Adresse ist dann trotzdem die falsche und wird geloest.
        try {
            $newFeedsProfileId = $feedsApiClient->createProfile(
                (string) $socialNetworkProfile->getIdentifier(),
                (string) $socialNetworkProfile->getNetwork(),
            )->getId();
        } catch (\Exception $e) {
            $logger->error('Failed to create profile in Feeds API: ' . $e->getMessage());
        }

        $socialNetworkProfile->setFeedsProfileId($newFeedsProfileId);

        if (null !== $oldFeedsProfileId && $oldFeedsProfileId !== $newFeedsProfileId) {
            if ($feedsProfileReleaser->release($oldFeedsProfileId, $socialNetworkProfile)) {
                return;
            }

            // Die alte Adresse bleibt als abgeschaltetes Profil mit ihrer Feeds-ID
            // stehen, damit criticalmass:social-network:release-from-feeds das
            // Loesen nachholt.
            $this->managerRegistry->getManager()->persist((new SocialNetworkProfile())
                ->setUser($socialNetworkProfile->getUser())
                ->setCity($socialNetworkProfile->getCity())
                ->setRide($socialNetworkProfile->getRide())
                ->setSubride($socialNetworkProfile->getSubride())
                ->setIdentifier((string) $before[0])
                ->setNetwork((string) $before[1])
                ->setCreatedAt($socialNetworkProfile->getCreatedAt())
                ->setCreatedBy($socialNetworkProfile->getCreatedBy())
                ->setEnabled(false)
                ->setFeedsProfileId($oldFeedsProfileId));
        }
    }
}
