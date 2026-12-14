<?php declare(strict_types=1);

namespace Tests\Criticalmass\PhotoImport\PhotoDecider;

use App\Criticalmass\PhotoImport\PhotoDecider\PhotoDecider;
use App\Entity\PhotoImportCandidate;
use App\Entity\Ride;
use App\Entity\User;
use App\Repository\ParticipationRepository;
use App\Repository\RideRepository;
use App\Repository\TrackRepository;
use PHPUnit\Framework\TestCase;

class PhotoDeciderTest extends TestCase
{
    public function testUndatedGalleryIsParked(): void
    {
        $repository = $this->createMock(RideRepository::class);
        $repository->expects(self::never())->method('findByDate');

        self::assertNull($this->decider($repository)->decideForGallery(null, [$this->candidate()]));
    }

    public function testGalleryWithoutMatchingRideIsParked(): void
    {
        $repository = $this->repositoryReturning([]);

        self::assertNull($this->decider($repository)->decideForGallery(new \DateTime('2024-06-01'), [$this->candidate()]));
    }

    public function testSingleRideWithoutGpsIsMatchedOnDateAlone(): void
    {
        $ride = $this->ride(null, null);
        $repository = $this->repositoryReturning([$ride]);

        self::assertSame($ride, $this->decider($repository)->decideForGallery(new \DateTime('2024-06-01'), [$this->candidate()]));
    }

    public function testSeveralRidesWithoutGpsAreParked(): void
    {
        $repository = $this->repositoryReturning([$this->ride(null, null), $this->ride(null, null)]);

        // No coordinates to disambiguate between two rides on the same day → park.
        self::assertNull($this->decider($repository)->decideForGallery(new \DateTime('2024-06-01'), [$this->candidate()]));
    }

    public function testGpsPicksTheNearestRide(): void
    {
        $farRide = $this->ride(0.0, 0.0);
        $nearRide = $this->ride(52.50, 13.40);
        $repository = $this->repositoryReturning([$farRide, $nearRide]);

        $candidates = [
            $this->candidate(52.51, 13.41),
            $this->candidate(52.49, 13.39),
        ];

        self::assertSame($nearRide, $this->decider($repository)->decideForGallery(new \DateTime('2024-06-01'), $candidates));
    }

    public function testGpsBeyondRadiusIsParked(): void
    {
        // The only ride that day is ~5800 km away from where the photos were taken.
        $repository = $this->repositoryReturning([$this->ride(0.0, 0.0)]);

        self::assertNull($this->decider($repository)->decideForGallery(new \DateTime('2024-06-01'), [$this->candidate(52.50, 13.40)]));
    }

    public function testSingleRideOfTheDayIsOnlyASuggestion(): void
    {
        $repository = $this->repositoryReturning([$this->ride(null, null)]);

        self::assertNull($this->decider($repository)->decideConfidently(new \DateTime('2024-06-01'), [$this->candidate()]));
    }

    public function testGpsCloseToTheMeetingPointIsConfident(): void
    {
        $ride = $this->ride(52.50, 13.40);
        $repository = $this->repositoryReturning([$this->ride(48.14, 11.58), $ride]);

        self::assertSame($ride, $this->decider($repository)->decideConfidently(new \DateTime('2024-06-01'), [$this->candidate(52.52, 13.42)]));
    }

    public function testGpsThirtyKilometresAwayIsASuggestionButNotConfident(): void
    {
        $ride = $this->ride(52.50, 13.40);
        $repository = $this->repositoryReturning([$ride]);
        $candidates = [$this->candidate(52.77, 13.40)];

        self::assertNull($this->decider($repository)->decideConfidently(new \DateTime('2024-06-01'), $candidates));
        self::assertSame($ride, $this->decider($repository)->decideForGallery(new \DateTime('2024-06-01'), $candidates));
    }

    public function testOwnTrackDecidesBetweenSeveralRidesWithoutGps(): void
    {
        $ridden = $this->ride(null, null);
        $rides = [$this->ride(null, null), $ridden];

        $tracks = $this->createMock(TrackRepository::class);
        $tracks->method('findRidesWithVisibleTrack')->willReturn([$ridden]);

        $decider = new PhotoDecider($this->repositoryReturning($rides), $tracks, $this->createMock(ParticipationRepository::class));

        self::assertSame($ridden, $decider->decideConfidently(new \DateTime('2024-06-01'), [$this->candidate()->setUser(new User())]));
    }

    public function testTracksOnTwoRidesDecideNothing(): void
    {
        $rides = [$this->ride(null, null), $this->ride(null, null)];

        $tracks = $this->createMock(TrackRepository::class);
        $tracks->method('findRidesWithVisibleTrack')->willReturn($rides);

        $participations = $this->createMock(ParticipationRepository::class);
        $participations->expects(self::never())->method('findRidesAttendedBy');

        $decider = new PhotoDecider($this->repositoryReturning($rides), $tracks, $participations);

        self::assertNull($decider->decideConfidently(new \DateTime('2024-06-01'), [$this->candidate()->setUser(new User())]));
    }

    public function testParticipationDecidesWhenThereIsNoTrack(): void
    {
        $attended = $this->ride(null, null);
        $rides = [$attended, $this->ride(null, null)];

        $tracks = $this->createMock(TrackRepository::class);
        $tracks->method('findRidesWithVisibleTrack')->willReturn([]);

        $participations = $this->createMock(ParticipationRepository::class);
        $participations->method('findRidesAttendedBy')->willReturn([$attended]);

        $decider = new PhotoDecider($this->repositoryReturning($rides), $tracks, $participations);

        self::assertSame($attended, $decider->decideConfidently(new \DateTime('2024-06-01'), [$this->candidate()->setUser(new User())]));
    }

    public function testPhotosFarFromEveryRideIgnoreTrackAndParticipation(): void
    {
        $ride = $this->ride(52.50, 13.40);

        $tracks = $this->createMock(TrackRepository::class);
        $tracks->expects(self::never())->method('findRidesWithVisibleTrack');

        $decider = new PhotoDecider($this->repositoryReturning([$ride]), $tracks, $this->createMock(ParticipationRepository::class));

        self::assertNull($decider->decideConfidently(new \DateTime('2024-06-01'), [$this->candidate(41.38, 2.17)->setUser(new User())]));
    }

    /**
     * @param list<Ride> $rides
     */
    private function repositoryReturning(array $rides): RideRepository
    {
        $repository = $this->createMock(RideRepository::class);
        $repository->method('findByDate')->willReturn($rides);

        return $repository;
    }

    private function decider(RideRepository $repository): PhotoDecider
    {
        // Ohne Nutzer an den Kandidaten fragt der Decider weder Tracks noch Teilnahmen ab.
        return new PhotoDecider(
            $repository,
            $this->createMock(TrackRepository::class),
            $this->createMock(ParticipationRepository::class),
        );
    }

    private function ride(?float $latitude, ?float $longitude): Ride
    {
        $ride = $this->createMock(Ride::class);
        $ride->method('getLatitude')->willReturn($latitude);
        $ride->method('getLongitude')->willReturn($longitude);

        return $ride;
    }

    private function candidate(?float $latitude = null, ?float $longitude = null): PhotoImportCandidate
    {
        return (new PhotoImportCandidate())
            ->setLatitude($latitude)
            ->setLongitude($longitude);
    }
}
