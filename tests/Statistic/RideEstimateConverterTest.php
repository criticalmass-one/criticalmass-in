<?php declare(strict_types=1);

namespace Tests\Statistic;

use PHPUnit\Framework\Attributes\DataProvider;
use App\Criticalmass\Statistic\RideEstimateConverter\RideEstimateConverter;
use App\Entity\RideEstimate;
use App\Entity\Track;
use Doctrine\Persistence\ObjectManager;
use PHPUnit\Framework\TestCase;
use Doctrine\Persistence\ManagerRegistry;

class RideEstimateConverterTest extends TestCase
{
    public function testEstimateConverter(): void
    {
        $track = new Track();
        $track->setDistance(11.2);

        $manager = $this->createMock(ObjectManager::class);
        $manager
            ->expects($this->once())
            ->method('persist')
            ->with($this->callback(function (RideEstimate $estimate) use ($track): bool {
                return $estimate->getEstimatedDistance() === 11.2
                    && $estimate->getTrack() === $track;
            }));

        $manager
            ->expects($this->once())
            ->method('flush');

        $registry = $this->createMock(ManagerRegistry::class);
        $registry
            ->expects($this->exactly(2))
            ->method('getManager')
            ->willReturn($manager);

        $converter = new RideEstimateConverter($registry);

        $converter->addEstimateFromTrack($track);
    }

    public function testEstimateConverterWithExistingEstimate(): void
    {
        $track = new Track();
        $track->setDistance(11.2);

        $rideEstimate = new RideEstimate();
        $rideEstimate
            ->setTrack($track)
            ->setEstimatedDistance(11.2);

        $track->setRideEstimate($rideEstimate);

        $registry = $this->createMock(ManagerRegistry::class);
        $registry
            ->expects($this->never())
            ->method('getManager');

        $converter = new RideEstimateConverter($registry);

        $converter->addEstimateFromTrack($track);
    }

    #[DataProvider('times')]
    public function testDurationAndDistanceStayWithinTheFrame(string $start, string $end, float $distance, ?float $expectedDuration, ?float $expectedDistance): void
    {
        $track = new Track();
        $track->setDistance($distance);
        $track->setStartDateTime(new \DateTime($start));
        $track->setEndDateTime(new \DateTime($end));

        $this->converter()->addEstimateFromTrack($track, false);

        $this->assertSame($expectedDuration, $track->getRideEstimate()?->getEstimatedDuration());
        $this->assertSame($expectedDistance, $track->getRideEstimate()->getEstimatedDistance());
    }

    /** @return iterable<string, array{string, string, float, ?float, ?float}> */
    public static function times(): iterable
    {
        yield 'usual' => ['2026-05-29 19:00', '2026-05-29 21:30', 25.0, 2.5, 25.0];
        yield 'end before start' => ['2026-05-29 19:00', '2026-05-29 12:30', 25.0, null, 25.0];
        yield 'years apart' => ['1970-01-01 00:00', '2026-05-29 12:30', 25000.0, null, null];
    }

    public function testOnlyVisibleTracksGiveAnEstimate(): void
    {
        $hidden = (new Track())->setEnabled(false);
        $hidden->setDistance(10.0);
        $deleted = (new Track())->setDeleted(true);
        $deleted->setDistance(10.0);

        $this->converter()->addEstimateFromTrack($hidden)->addEstimateFromTrack($deleted);

        $this->assertNull($hidden->getRideEstimate());
        $this->assertNull($deleted->getRideEstimate());
    }

    private function converter(): RideEstimateConverter
    {
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($this->createStub(ObjectManager::class));

        return new RideEstimateConverter($registry);
    }
}
