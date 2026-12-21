<?php declare(strict_types=1);

namespace App\DataFixtures;

use App\Entity\Ride;
use App\Entity\Track;
use App\Entity\TrackPolyline;
use App\Entity\User;
use App\Enum\PolylineResolution;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\Persistence\ObjectManager;

class TrackFixtures extends Fixture implements DependentFixtureInterface
{
    public const HAMBURG_TRACK_1_REFERENCE = 'track-hamburg-1';
    public const HAMBURG_TRACK_2_REFERENCE = 'track-hamburg-2';
    public const BERLIN_TRACK_1_REFERENCE = 'track-berlin-1';
    public const MUNICH_TRACK_1_REFERENCE = 'track-munich-1';
    public const DELETED_TRACK_REFERENCE = 'track-deleted';
    public const DISABLED_TRACK_REFERENCE = 'track-disabled';

    /** Strava-Aktivitaeten der beiden Strava-Tracks: duerfen nie die API verlassen. */
    public const HAMBURG_TRACK_2_STRAVA_ACTIVITY_ID = 11112222333;
    public const DISABLED_TRACK_STRAVA_ACTIVITY_ID = 44445555666;

    /**
     * Gesperrte und geloeschte Tracks liegen auf einer eigenen Strecke, damit
     * ein Test erkennt, wenn ihre Polylinie irgendwo herausgeht (F3).
     */
    public const HIDDEN_TRACK_OFFSET = 0.05;

    public function load(ObjectManager $manager): void
    {
        /** @var User $regularUser */
        $regularUser = $this->getReference(UserFixtures::REGULAR_USER_REFERENCE, User::class);
        /** @var User $cyclistUser */
        $cyclistUser = $this->getReference(UserFixtures::CYCLIST_USER_REFERENCE, User::class);

        /** @var Ride $hamburgRidePast */
        $hamburgRidePast = $this->getReference(RideFixtures::HAMBURG_RIDE_PAST_REFERENCE, Ride::class);
        /** @var Ride $berlinRidePast */
        $berlinRidePast = $this->getReference(RideFixtures::BERLIN_RIDE_PAST_REFERENCE, Ride::class);
        /** @var Ride $munichRidePast */
        $munichRidePast = $this->getReference(RideFixtures::MUNICH_RIDE_PAST_REFERENCE, Ride::class);

        $hamburgTrack1 = $this->createTrack(
            $hamburgRidePast,
            $regularUser,
            'testuser',
            Track::TRACK_SOURCE_GPX,
            15.5,
            2.5,
            1250
        );
        $this->addReference(self::HAMBURG_TRACK_1_REFERENCE, $hamburgTrack1);
        $manager->persist($hamburgTrack1);

        $hamburgTrack2 = $this->createTrack(
            $hamburgRidePast,
            $cyclistUser,
            'cyclist',
            Track::TRACK_SOURCE_STRAVA,
            16.2,
            2.75,
            1380
        );
        $hamburgTrack2->setStravaActivityId(self::HAMBURG_TRACK_2_STRAVA_ACTIVITY_ID);
        $this->addReference(self::HAMBURG_TRACK_2_REFERENCE, $hamburgTrack2);
        $manager->persist($hamburgTrack2);

        $berlinTrack1 = $this->createTrack(
            $berlinRidePast,
            $regularUser,
            'testuser',
            Track::TRACK_SOURCE_GPX,
            18.0,
            3.0,
            1520
        );
        $this->addReference(self::BERLIN_TRACK_1_REFERENCE, $berlinTrack1);
        $manager->persist($berlinTrack1);

        $munichTrack1 = $this->createTrack(
            $munichRidePast,
            $cyclistUser,
            'cyclist',
            Track::TRACK_SOURCE_CRITICALMAPS,
            12.5,
            2.0,
            980
        );
        $this->addReference(self::MUNICH_TRACK_1_REFERENCE, $munichTrack1);
        $manager->persist($munichTrack1);

        $deletedTrack = $this->createTrack(
            $hamburgRidePast,
            $regularUser,
            'testuser',
            Track::TRACK_SOURCE_GPX,
            14.0,
            2.0,
            1100,
            self::HIDDEN_TRACK_OFFSET
        );
        $deletedTrack->setDeleted(true);
        $this->addReference(self::DELETED_TRACK_REFERENCE, $deletedTrack);
        $manager->persist($deletedTrack);

        $disabledTrack = $this->createTrack(
            $berlinRidePast,
            $cyclistUser,
            'cyclist',
            Track::TRACK_SOURCE_STRAVA,
            13.0,
            1.5,
            900,
            self::HIDDEN_TRACK_OFFSET
        );
        $disabledTrack->setEnabled(false);
        $disabledTrack->setStravaActivityId(self::DISABLED_TRACK_STRAVA_ACTIVITY_ID);
        $this->addReference(self::DISABLED_TRACK_REFERENCE, $disabledTrack);
        $manager->persist($disabledTrack);

        $manager->flush();
    }

    private function createTrack(
        Ride $ride,
        User $user,
        string $username,
        string $source,
        float $distance,
        float $durationHours,
        int $points,
        float $offset = 0.0
    ): Track {
        $startDateTime = clone $ride->getDateTime();
        $endDateTime = clone $startDateTime;
        $endDateTime->modify('+' . (int)($durationHours * 60) . ' minutes');

        $track = new Track();
        $track
            ->setRide($ride)
            ->setUser($user)
            ->setUsername($username)
            ->setSource($source)
            ->setDistance($distance)
            ->setPoints($points)
            ->setStartDateTime($startDateTime)
            ->setEndDateTime($endDateTime)
            ->setCreationDateTime(new \DateTime())
            ->setEnabled(true)
            ->setDeleted(false)
            ->setReviewed(true);

        $polylineString = $this->generateSamplePolyline($ride, $offset);

        foreach (PolylineResolution::cases() as $resolution) {
            $trackPolyline = new TrackPolyline();
            $trackPolyline
                ->setResolution($resolution)
                ->setPolyline($polylineString)
                ->setNumPoints(10);

            $track->addTrackPolyline($trackPolyline);
        }

        return $track;
    }

    private function generateSamplePolyline(Ride $ride, float $offset = 0.0): string
    {
        return $this->generatePolyline($ride->getLatitude() + $offset, $ride->getLongitude() + $offset);
    }

    private function generatePolyline(float $lat, float $lng): string
    {
        $points = [];
        for ($i = 0; $i < 10; $i++) {
            $points[] = [
                $lat + ($i * 0.001),
                $lng + ($i * 0.001),
            ];
        }

        return $this->encodePolyline($points);
    }

    private function encodePolyline(array $points): string
    {
        $encodedString = '';
        $prevLat = 0;
        $prevLng = 0;

        foreach ($points as $point) {
            $lat = (int)round($point[0] * 1e5);
            $lng = (int)round($point[1] * 1e5);

            $dLat = $lat - $prevLat;
            $dLng = $lng - $prevLng;

            $prevLat = $lat;
            $prevLng = $lng;

            $encodedString .= $this->encodeNumber($dLat);
            $encodedString .= $this->encodeNumber($dLng);
        }

        return $encodedString;
    }

    private function encodeNumber(int $num): string
    {
        $sgn_num = $num << 1;
        if ($num < 0) {
            $sgn_num = ~$sgn_num;
        }

        $encoded = '';
        while ($sgn_num >= 0x20) {
            $encoded .= chr((0x20 | ($sgn_num & 0x1f)) + 63);
            $sgn_num >>= 5;
        }
        $encoded .= chr($sgn_num + 63);

        return $encoded;
    }

    public function getDependencies(): array
    {
        return [
            RideFixtures::class,
            UserFixtures::class,
        ];
    }
}
