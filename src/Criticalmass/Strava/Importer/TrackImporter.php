<?php declare(strict_types=1);

namespace App\Criticalmass\Strava\Importer;

use App\Criticalmass\Geo\GpxService\GpxServiceInterface;
use App\Criticalmass\Strava\Stream\StreamFactory;
use App\Criticalmass\Strava\Stream\StreamList;
use App\Criticalmass\Strava\Token\StravaTokenStorage;
use App\Criticalmass\UploadFaker\UploadFakerInterface;
use App\Entity\Ride;
use App\Entity\Track;
use App\Entity\User;
use Doctrine\Persistence\ManagerRegistry;
use Iamstuartwilson\StravaApi;
use Symfony\Component\HttpFoundation\RequestStack;

class TrackImporter implements TrackImporterInterface
{
    private int $activityId;
    private User $user;
    private Ride $ride;
    private StravaApi $api;
    private ?\stdClass $activity = null;
    private const string API_URI = 'https://www.strava.com/api/v3/';
    private const string RESOULUTION = 'high';

    protected $types = [
        'time',
        'latlng',
        'altitude',
    ];

    public function __construct(
        private readonly GpxServiceInterface $gpxService,
        private readonly RequestStack $requestStack,
        private readonly ManagerRegistry $registry,
        private readonly UploadFakerInterface $uploadFaker,
        string $stravaClientId,
        string $stravaSecret
    )
    {
        $this->api = $this->createApi((int)$stravaClientId, $stravaSecret);
    }

    protected function createApi(int $stravaClientId, string $stravaSecret): StravaApi
    {
        $api = new StravaApi($stravaClientId, $stravaSecret);

        $session = $this->requestStack->getSession();

        /** @var StravaTokenStorage $token */
        $token = $session->get('strava_token');
        $api = StravaTokenStorage::setAccessToken($api, $token);

        return $api;
    }

    public function setUser(User $user): TrackImporterInterface
    {
        $this->user = $user;

        return $this;
    }

    public function setRide(Ride $ride): TrackImporterInterface
    {
        $this->ride = $ride;

        return $this;
    }

    public function setStravaActivityId(int $activityId): TrackImporterInterface
    {
        $this->activityId = $activityId;

        return $this;
    }

    protected function getActivity(bool $allEfforts = true): \stdClass
    {
        if (!$this->activity) {
            $this->activity = $this->api->get(sprintf('activities/%d', $this->activityId));
        }

        return $this->activity;
    }

    protected function getActivityStreamList(): StreamList
    {
        $response = $this->api->get(sprintf('/activities/%d/streams', $this->activityId), [
            'keys' => implode(',', $this->types),
            'key_by_type' => true,
        ]);

        return StreamFactory::build($response);
    }

    protected function getStartDateTime(): \DateTime
    {
        $activity = $this->getActivity();

        [$offset, $timezoneIdentifier] = explode(' ', (string) $activity->timezone);

        $startDateTime = new \DateTime($activity->start_date);
        $startDateTime->setTimezone(new \DateTimeZone($timezoneIdentifier));

        return $startDateTime;
    }

    protected function getStartDateTimestamp(): int
    {
        return $this->getStartDateTime()->getTimestamp();
    }

    protected function createTrack(): Track
    {
        $track = new Track();
        $track
            ->setStravaActivityId($this->activityId)
            ->setSource(Track::TRACK_SOURCE_STRAVA)
            ->setApp($this->getActivity()->device_name ?? null)
            ->setUser($this->user)
            ->setRide($this->ride)
            ->setUsername($this->user->getUsername());

        return $track;
    }

    public function importTrack(): Track
    {
        $startDateTime = $this->getStartDateTime();
        $streamList = $this->getActivityStreamList();

        $latLngData = $streamList->getStream('latlng')->getData();
        $altitudeData = $streamList->getStream('altitude')->getData();
        $timeData = $streamList->getStream('time')->getData();

        $gpxFile = $this->gpxService->createGpxFromStravaStream(
            $latLngData,
            $altitudeData,
            $timeData,
            $startDateTime
        );

        $fileContent = $this->gpxService->toXmlString($gpxFile);

        $track = $this->createTrack();

        $tmpFilename = $this->uploadFaker->fakeUpload($track, 'trackFile', $fileContent, 'upload.gpx');

        $em = $this->registry->getManager();

        try {
            $em->persist($track);
            $em->flush();
        } finally {
            $this->uploadFaker->discard($tmpFilename);
        }

        return $track;
    }
}
