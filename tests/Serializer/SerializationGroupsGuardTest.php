<?php declare(strict_types=1);

namespace Tests\Serializer;

use App\Entity\City;
use App\Entity\CitySlug;
use App\Entity\Post;
use App\Entity\Ride;
use App\Entity\SocialNetworkProfile;
use App\Entity\Subride;
use App\Entity\Track;
use App\Entity\TrackPolyline;
use App\Entity\User;
use App\Enum\PolylineResolution;
use App\Serializer\CriticalSerializer;
use App\Serializer\CriticalSerializerInterface;
use App\Serializer\UngroupedSerializationException;
use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * F3 der Sicherheitspruefung vom 21.12.2026: Entities gehen nur noch mit
 * ausdruecklich genannten Gruppen hinaus, und Relationen geben gesperrte oder
 * geloeschte Tracks, Beitraege und Profile auch dann nicht her.
 */
class SerializationGroupsGuardTest extends TestCase
{
    /**
     * @return array<string, array{mixed}>
     */
    public static function ungroupedEntityProvider(): array
    {
        return [
            'entity' => [new Ride()],
            'list of entities' => [[new Subride()]],
            'collection of entities' => [new ArrayCollection([new Track()])],
            'nested list' => [['data' => [new City()]]],
        ];
    }

    #[DataProvider('ungroupedEntityProvider')]
    public function testEntitiesAreNeverSerializedWithoutGroups(mixed $data): void
    {
        $this->expectException(UngroupedSerializationException::class);

        (new CriticalSerializer())->serialize($data, 'json');
    }

    public function testEmptyGroupListCountsAsUngrouped(): void
    {
        $this->expectException(UngroupedSerializationException::class);

        (new CriticalSerializer())->serialize(new Ride(), 'json', ['groups' => []]);
    }

    public function testPlainDataNeedsNoGroups(): void
    {
        self::assertSame('{"status":"ok"}', (new CriticalSerializer())->serialize(['status' => 'ok'], 'json'));
    }

    /**
     * Der Ausweg ist nur fuer Tests gedacht.
     */
    public function testAllowUngroupedIsNotUsedInApplicationCode(): void
    {
        $offenders = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__ . '/../../src'));

        foreach ($iterator as $file) {
            if (!$file->isFile() || 'php' !== $file->getExtension() || str_contains($file->getPathname(), '/src/Serializer/')) {
                continue;
            }

            if (str_contains((string) file_get_contents($file->getPathname()), 'ALLOW_UNGROUPED')) {
                $offenders[] = $file->getPathname();
            }
        }

        self::assertSame([], $offenders);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function rideContextProvider(): array
    {
        return [
            'ride-details' => [['groups' => ['ride-details']]],
            'extended-ride-list' => [['groups' => ['ride-list', 'extended-ride-list']]],
            'subride-list' => [['groups' => ['subride-list', 'extended-subride-list']]],
            'ohne Gruppen' => [[CriticalSerializerInterface::ALLOW_UNGROUPED => true]],
        ];
    }

    /** @param array<string, mixed> $context */
    #[DataProvider('rideContextProvider')]
    public function testRideHidesWithdrawnTracksPostsAndProfiles(array $context): void
    {
        $ride = $this->createRide();
        $subride = (new Subride())->setRide($ride)->setTitle('Zubringer')->setDateTime(new \DateTime('2026-09-25 18:30:00'));

        foreach ([$ride, $subride] as $subject) {
            $json = (new CriticalSerializer())->serialize($subject, 'json', $context);

            self::assertStringNotContainsString('versteckt', $json);
            self::assertStringNotContainsString('geheime_route', $json);
            self::assertStringNotContainsString('abgeschaltet', $json);
            self::assertStringNotContainsString('4242424242', $json);
        }

        if (isset($context['groups']) && in_array('ride-details', $context['groups'], true)) {
            $data = json_decode((new CriticalSerializer())->serialize($ride, 'json', $context), true);
            self::assertCount(1, $data['tracks']);
            self::assertCount(1, $data['posts']);
            self::assertCount(1, $data['social_network_profiles']);
        }
    }

    public function testCityNeverSerializesItsCurrentRideOrDisabledProfiles(): void
    {
        $city = new City();
        $city->setMainSlug(new CitySlug('hamburg'));
        $ride = $this->createRide();
        $ride->setDateTime(new \DateTime('+1 week'));
        $city->addRide($ride);
        $city->addSocialNetworkProfile((new SocialNetworkProfile())->setNetwork('homepage')->setIdentifier('https://example.org/abgeschaltet')->setEnabled(false));

        foreach ([['groups' => City::DETAIL_GROUPS], [CriticalSerializerInterface::ALLOW_UNGROUPED => true]] as $context) {
            $json = (new CriticalSerializer())->serialize($city, 'json', $context);

            self::assertStringNotContainsString('current_ride', $json);
            self::assertStringNotContainsString('geheime_route', $json);
            self::assertStringNotContainsString('abgeschaltet', $json);
        }
    }

    public function testProfileInternalsOnlyInTheServiceGroup(): void
    {
        $profile = (new SocialNetworkProfile())
            ->setNetwork('instagram')
            ->setIdentifier('https://instagram.com/cm')
            ->setLastFetchFailureError('interner Fehler')
            ->setFeedsProfileId(42)
            ->setAdditionalData(['a' => 1]);

        foreach (['ride-list', 'ride-details'] as $group) {
            $data = json_decode((new CriticalSerializer())->serialize($profile, 'json', ['groups' => [$group]]), true);

            self::assertArrayNotHasKey('last_fetch_failure_error', $data);
            self::assertArrayNotHasKey('feeds_profile_id', $data);
            self::assertArrayNotHasKey('additional_data', $data);
            self::assertSame('https://instagram.com/cm', $data['identifier']);
        }

        // Oeffentliche Profil-Endpunkte: additional_data fuer feeds, sonst nichts Internes.
        $data = json_decode((new CriticalSerializer())->serialize($profile, 'json', ['groups' => ['socialnetwork-profile']]), true);
        self::assertArrayNotHasKey('last_fetch_failure_error', $data);
        self::assertArrayNotHasKey('feeds_profile_id', $data);
        self::assertSame(['a' => 1], $data['additional_data']);

        $data = json_decode((new CriticalSerializer())->serialize($profile, 'json', ['groups' => ['socialnetwork-profile', SocialNetworkProfile::INTERNAL_GROUP]]), true);
        self::assertSame('interner Fehler', $data['last_fetch_failure_error']);
        self::assertSame(42, $data['feeds_profile_id']);
    }

    private function createRide(): Ride
    {
        $ride = new Ride();
        $ride->setDateTime(new \DateTime('2026-09-25 17:00:00'));

        $ride->addTrack($this->createTrack('sichtbar', 'oeffentliche_route', true, false));
        $ride->addTrack($this->createTrack('versteckt-geloescht', 'geheime_route', true, true));
        $ride->addTrack($this->createTrack('versteckt-gesperrt', 'geheime_route', false, false));

        $ride->addPost((new Post())->setText('sichtbar')->setEnabled(true));
        $ride->addPost((new Post())->setText('versteckt')->setEnabled(false));

        $ride->addSocialNetworkProfile((new SocialNetworkProfile())->setNetwork('homepage')->setIdentifier('https://example.org/aktiv'));
        $ride->addSocialNetworkProfile((new SocialNetworkProfile())->setNetwork('homepage')->setIdentifier('https://example.org/abgeschaltet')->setEnabled(false));

        return $ride;
    }

    private function createTrack(string $username, string $polyline, bool $enabled, bool $deleted): Track
    {
        $track = (new Track())
            ->setUser((new User())->setUsername($username))
            ->setEnabled($enabled)
            ->setDeleted($deleted)
            ->setStravaActivityId(4242424242);

        $track->addTrackPolyline((new TrackPolyline())->setResolution(PolylineResolution::COARSE)->setPolyline($polyline)->setNumPoints(2));

        return $track;
    }
}
