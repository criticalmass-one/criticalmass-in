<?php declare(strict_types=1);

namespace App\Controller\Track;

use Flagception\Bundle\FlagceptionBundle\Attribute\Feature;
use App\Controller\AbstractController;
use App\Criticalmass\Router\ObjectRouterInterface;
use App\Criticalmass\Strava\Importer\TrackImporterInterface;
use App\Criticalmass\Strava\OAuth\StravaOAuthState;
use App\Criticalmass\Strava\Token\StravaTokenStorage;
use App\Criticalmass\Util\DateTimeUtil;
use App\Entity\Ride;
use App\Event\Track\TrackUploadedEvent;
use Doctrine\Persistence\ManagerRegistry;
use Iamstuartwilson\StravaApi;
use Strava\API\OAuth;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Abgeschaltet seit 12/2026: Stravas API-Bedingungen verbieten, importierte Aktivitäten
 * dauerhaft zu speichern und anderen zu zeigen. Tracks kommen als Datei über /upload.
 */
#[Feature('strava_track_upload')]
class StravaController extends AbstractController
{
    public function __construct(
        ManagerRegistry $managerRegistry,
        private readonly string $stravaClientId,
        private readonly string $stravaSecret
    )
    {
        parent::__construct($managerRegistry);
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/{citySlug}/{rideIdentifier}/stravaauth', name: 'caldera_criticalmass_strava_auth', methods: ['GET'], priority: 130)]
    public function authAction(Request $request, Ride $ride, ObjectRouterInterface $objectRouter, StravaOAuthState $oauthState): Response
    {
        $redirect = $request->getUriForPath($objectRouter->generate($ride, 'caldera_criticalmass_strava_token'));

        $api = $this->createApi();

        $authenticationUrl = $api->authenticationUrl(
            $redirect,
            'auto',
            'activity:read_all',
            $oauthState->issue($request->getSession())
        );

        return $this->render('Strava/auth.html.twig', [
            'authorizationUrl' => $authenticationUrl,
            'ride' => $ride,
        ]);
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/{citySlug}/{rideIdentifier}/stravatoken', name: 'caldera_criticalmass_strava_token', methods: ['GET'], priority: 130)]
    public function tokenAction(Request $request, Ride $ride, ObjectRouterInterface $objectRouter, SessionInterface $session, StravaOAuthState $oauthState): Response
    {
        // Nur der Code, den diese Sitzung selbst bei Strava angefordert hat (state).
        if (!$oauthState->consume($session, $request->query->get('state'))) {
            return $this->redirect($objectRouter->generate($ride, 'caldera_criticalmass_strava_auth'));
        }

        $api = $this->createApi();

        $code = $request->query->get('code');
        $result = $api->tokenExchange($code);

        try {
            $token = StravaTokenStorage::createFromStravaResponse($result);

            $session->set('strava_token', $token);
            return $this->redirect($objectRouter->generate($ride, 'caldera_criticalmass_strava_list'));
        } catch (\Exception $e) {
            return $this->redirect($objectRouter->generate($ride, 'caldera_criticalmass_strava_auth'));
        }
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/{citySlug}/{rideIdentifier}/stravalist', name: 'caldera_criticalmass_strava_list', priority: 130)]
    public function listridesAction(Ride $ride, SessionInterface $session): Response
    {
        $afterDateTime = DateTimeUtil::getDayStartDateTime($ride->getDateTime());
        $beforeDateTime = DateTimeUtil::getDayEndDateTime($ride->getDateTime());

        $api = $this->createApi();

        StravaTokenStorage::setAccessToken($api, $session->get('strava_token'));

        $activities = $api->get(
            '/athlete/activities', [
                'before' => $beforeDateTime->getTimestamp(),
                'after' => $afterDateTime->getTimestamp(),
                'page' => 1,
                'per_page' => 50,
            ]
        );

        return $this->render('Strava/list.html.twig', [
            'activities' => $activities,
            'ride' => $ride,
        ]);
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/{citySlug}/{rideIdentifier}/stravaimport', name: 'caldera_criticalmass_strava_import', priority: 130)]
    public function importAction(Request $request, UserInterface $user, EventDispatcherInterface $eventDispatcher, ObjectRouterInterface $objectRouter, Ride $ride, TrackImporterInterface $trackImporter): Response
    {
        $activityId = (int) $request->query->get('activityId');

        $track = $trackImporter
            ->setStravaActivityId($activityId)
            ->setRide($ride)
            ->setUser($user)
            ->importTrack();

        $eventDispatcher->dispatch(new TrackUploadedEvent($track), TrackUploadedEvent::NAME);

        $this->addTrackPrivacyFlash($track);

        return $this->redirect($objectRouter->generate($track));
    }

    protected function initOauthForRide(Request $request, Ride $ride, ObjectRouterInterface $objectRouter): OAuth
    {
        $redirectUri = $request->getUriForPath($objectRouter->generate($ride, 'caldera_criticalmass_strava_token'));

        $oauthOptions = [
            'clientId' => $this->stravaClientId,
            'clientSecret' => $this->stravaSecret,
            'redirectUri' => $redirectUri,
            'scope' => 'read',
        ];

        return new OAuth($oauthOptions);
    }

    protected function createApi(): StravaApi
    {
        $api = new StravaApi($this->stravaClientId, $this->stravaSecret);

        return $api;
    }
}
