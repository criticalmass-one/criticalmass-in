<?php declare(strict_types=1);

namespace App\Controller\SocialNetwork;

use App\Controller\AbstractController;
use App\Criticalmass\Router\ObjectRouterInterface;
use App\Criticalmass\SocialNetwork\EntityNetworkDetector\EntityNetworkDetectorInterface;
use App\Criticalmass\SocialNetwork\FeedsApi\FeedsApiClientInterface;
use App\Criticalmass\SocialNetwork\Helper\SocialNetworkHelperInterface;
use App\Criticalmass\Util\ClassUtil;
use App\Entity\City;
use App\Entity\Ride;
use App\Entity\SocialNetworkProfile;
use App\Entity\User;
use App\EntityInterface\SocialNetworkProfileAble;
use App\Factory\SocialNetworkProfile\SocialNetworkProfileFactoryInterface;
use App\Form\Type\SocialNetworkProfileAddType;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;

class SocialNetworkController extends AbstractController
{
    private const string DEFAULT_NETWORK = 'homepage';

    #[Route(
        '/{citySlug}/{rideIdentifier}/socialnetwork/add',
        name: 'criticalmass_socialnetwork_ride_add',
        priority: 60
    )]
    #[Route(
        '/{citySlug}/socialnetwork/add',
        name: 'criticalmass_socialnetwork_city_add',
        priority: 60
    )]
    public function addAction(
        Request $request,
        EntityNetworkDetectorInterface $networkDetector,
        ObjectRouterInterface $objectRouter,
        SocialNetworkProfileFactoryInterface $networkProfileFactory,
        SocialNetworkHelperInterface $socialNetworkHelper,
        FeedsApiClientInterface $feedsApiClient,
        LoggerInterface $logger,
        #[Target] RateLimiterFactoryInterface $socialnetworkAddLimiter,
        ?City $city = null,
        ?Ride $ride = null,
        ?UserInterface $user = null
    ): Response {
        if (!$user) {
            return $this->redirectToRoute('login');
        }

        $socialNetworkProfile = $networkProfileFactory
            ->withCreatedBy($user)
            ->build();

        if ($city) {
            $socialNetworkProfile->setCity($city);
        } elseif ($ride) {
            $socialNetworkProfile->setRide($ride);
        }

        $form = $this->createForm(
            SocialNetworkProfileAddType::class,
            $socialNetworkProfile
        );

        if (Request::METHOD_POST === $request->getMethod()) {
            return $this->addPostAction($request, $form, $networkDetector, $objectRouter, $socialNetworkHelper, $feedsApiClient, $logger, $socialnetworkAddLimiter, $city, $ride);
        }

        return $this->addGetAction($request, $form, $networkDetector, $objectRouter, $socialNetworkHelper, $city, $ride);
    }

    protected function addPostAction(
        Request $request,
        FormInterface $form,
        EntityNetworkDetectorInterface $networkDetector,
        ObjectRouterInterface $objectRouter,
        SocialNetworkHelperInterface $socialNetworkHelper,
        FeedsApiClientInterface $feedsApiClient,
        LoggerInterface $logger,
        RateLimiterFactoryInterface $socialnetworkAddLimiter,
        ?City $city = null,
        ?Ride $ride = null
    ): Response {
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var SocialNetworkProfile $socialNetworkProfile */
            $socialNetworkProfile = $form->getData();

            $user = $this->getUser();

            if (!$this->isGranted('ROLE_ADMIN') && $user instanceof User
                && !$socialnetworkAddLimiter->create('user-' . $user->getId())->consume()->isAccepted()) {
                $this->addFlash('danger', 'Du hast heute schon sehr viele Profile eingetragen. Morgen geht es wieder.');

                return $this->addGetAction($request, $form, $networkDetector, $objectRouter, $socialNetworkHelper);
            }

            if ($ride) {
                $socialNetworkProfile->setRide($ride);
            } elseif ($city) {
                $socialNetworkProfile->setCity($city);
            }

            $network = $networkDetector->detect($socialNetworkProfile);

            if ($network) {
                $socialNetworkProfile->setNetwork($network->getIdentifier());
            } else {
                $socialNetworkProfile->setNetwork(self::DEFAULT_NETWORK);
            }

            $this->managerRegistry->getManager()->persist($socialNetworkProfile);
            $this->managerRegistry->getManager()->flush();

            // Jedes Profil bei feeds loest bezahlte Abrufe aus (Bright Data rechnet je
            // Beitrag ab), und die Kennung ist frei waehlbar (F10). Direkt angemeldet
            // werden deshalb nur Profile der Administration; alle anderen bleiben ohne
            // feeds_profile_id stehen, bis die Administration sie einzeln mit
            // criticalmass:social-network:migrate-to-feeds --id=<id> freigibt; der
            // Sammellauf ohne --id laesst sie aus.
            if ($this->isGranted('ROLE_ADMIN')) {
                try {
                    $feedsProfile = $feedsApiClient->createProfile(
                        $socialNetworkProfile->getIdentifier(),
                        $socialNetworkProfile->getNetwork(),
                    );

                    $socialNetworkProfile->setFeedsProfileId($feedsProfile->getId());
                    $this->managerRegistry->getManager()->flush();
                } catch (\Exception $e) {
                    $logger->error('Failed to create profile in Feeds API: ' . $e->getMessage());
                }
            } else {
                $logger->info('Social network profile {id} ({network} "{identifier}") awaits approval for feeds.', [
                    'id' => $socialNetworkProfile->getId(),
                    'network' => $socialNetworkProfile->getNetwork(),
                    'identifier' => $socialNetworkProfile->getIdentifier(),
                ]);
            }

            $request->getSession()->getFlashBag()->add('success', 'Deine Änderungen wurden gespeichert.');

            $routeName = sprintf(
                'criticalmass_socialnetwork_%s_list',
                ClassUtil::getLowercaseShortname($socialNetworkHelper->getProfileAble($socialNetworkProfile))
            );

            return $this->redirect($objectRouter->generate(
                $socialNetworkHelper->getProfileAble($socialNetworkProfile),
                $routeName
            ));
        }

        return $this->addGetAction($request, $form, $networkDetector, $objectRouter, $socialNetworkHelper);
    }

    protected function addGetAction(
        Request $request,
        FormInterface $form,
        EntityNetworkDetectorInterface $networkDetector,
        ObjectRouterInterface $objectRouter,
        SocialNetworkHelperInterface $socialNetworkHelper,
        ?City $city = null,
        ?Ride $ride = null
    ): Response {
        $socialNetworkProfile = $form->getData();

        return $this->render('SocialNetwork/add.html.twig', [
            'form' => $form->createView(),
            'profileAbleType' => ClassUtil::getLowercaseShortname(
                $socialNetworkHelper->getProfileAble($socialNetworkProfile)
            ),
            'profileAble' => $socialNetworkHelper->getProfileAble($socialNetworkProfile),
        ]);
    }

    protected function getAddProfileForm(
        ObjectRouterInterface $router,
        SocialNetworkProfileAble $profileAble,
        SocialNetworkHelperInterface $socialNetworkHelper
    ): FormInterface {
        $socialNetworkProfile = new SocialNetworkProfile();

        $setMethodName = sprintf(
            'set%s',
            $socialNetworkHelper->getProfileAbleShortname($profileAble)
        );
        $socialNetworkProfile->$setMethodName($profileAble);

        return $this->createForm(
            SocialNetworkProfileAddType::class,
            $socialNetworkProfile,
            [
                'action' => $socialNetworkHelper->getRouteName(
                    $socialNetworkHelper->getProfileAble($socialNetworkProfile),
                    'add'
                ),
            ]
        );
    }
}
