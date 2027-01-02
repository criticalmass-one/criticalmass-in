<?php declare(strict_types=1);

namespace Tests\Statistic;

use App\Criticalmass\Statistic\RideEstimateCalculator\RideEstimateCalculator;
use App\Entity\Ride;
use App\Entity\RideEstimate;
use App\Entity\User;
use PHPUnit\Framework\TestCase;

class RideEstimateCalculatorTest extends TestCase
{
    public function testCalculatorWithoutEstimates(): void
    {
        $rideEstimateCalculator = new RideEstimateCalculator();

        $ride = new Ride();

        $ride = $rideEstimateCalculator
            ->setRide($ride)
            ->calculate()
            ->getRide();

        $this->assertEquals(0, $ride->getEstimatedDistance());
        $this->assertEquals(0, $ride->getEstimatedDuration());
        $this->assertEquals(0, $ride->getEstimatedParticipants());
    }

    public function testCalculatorWithOneDistanceEstimate(): void
    {
        $rideEstimateCalculator = new RideEstimateCalculator();

        $ride = new Ride();

        $estimateList = [
            (new RideEstimate())->setRide($ride)->setEstimatedDistance(42.3),
        ];

        $ride = $rideEstimateCalculator
            ->setRide($ride)
            ->setEstimates($estimateList)
            ->calculate()
            ->getRide();

        $this->assertEquals(42.3, $ride->getEstimatedDistance());
        $this->assertEquals(0, $ride->getEstimatedDuration());
        $this->assertEquals(0, $ride->getEstimatedParticipants());
    }

    public function testCalculatorWithOneDurationEstimate(): void
    {
        $rideEstimateCalculator = new RideEstimateCalculator();

        $ride = new Ride();

        $estimateList = [
            (new RideEstimate())->setRide($ride)->setEstimatedDuration(2.5),
        ];

        $ride = $rideEstimateCalculator
            ->setRide($ride)
            ->setEstimates($estimateList)
            ->calculate()
            ->getRide();

        $this->assertEquals(0, $ride->getEstimatedDistance());
        $this->assertEquals(2.5, $ride->getEstimatedDuration());
        $this->assertEquals(0, $ride->getEstimatedParticipants());
    }

    public function testCalculatorWithOneParticipantEstimate(): void
    {
        $rideEstimateCalculator = new RideEstimateCalculator();

        $ride = new Ride();

        $estimateList = [
            (new RideEstimate())->setRide($ride)->setEstimatedParticipants(1234),
        ];

        $ride = $rideEstimateCalculator
            ->setRide($ride)
            ->setEstimates($estimateList)
            ->calculate()
            ->getRide();

        $this->assertEquals(0, $ride->getEstimatedDistance());
        $this->assertEquals(0, $ride->getEstimatedDuration());
        $this->assertEquals(1234, $ride->getEstimatedParticipants());
    }

    public function testCalculatorWithThreeDifferentEstimates(): void
    {
        $rideEstimateCalculator = new RideEstimateCalculator();

        $ride = new Ride();

        $estimateList = [
            (new RideEstimate())->setRide($ride)->setEstimatedDistance(50.5),
            (new RideEstimate())->setRide($ride)->setEstimatedDuration(3.2),
            (new RideEstimate())->setRide($ride)->setEstimatedParticipants(4321),
        ];

        $ride = $rideEstimateCalculator
            ->setRide($ride)
            ->setEstimates($estimateList)
            ->calculate()
            ->getRide();

        $this->assertEquals(50.5, $ride->getEstimatedDistance());
        $this->assertEquals(3.2, $ride->getEstimatedDuration());
        $this->assertEquals(4321, $ride->getEstimatedParticipants());
    }

    public function testCalculatorWithTwoEstimates(): void
    {
        $rideEstimateCalculator = new RideEstimateCalculator();

        $ride = new Ride();

        $estimateList = [
            (new RideEstimate())
                ->setRide($ride)
                ->setEstimatedDistance(10.5)
                ->setEstimatedDuration(3.5)
                ->setEstimatedParticipants(500),
            (new RideEstimate())
                ->setRide($ride)
                ->setEstimatedDistance(20.5)
                ->setEstimatedDuration(4.7)
                ->setEstimatedParticipants(600),
        ];

        $ride = $rideEstimateCalculator
            ->setRide($ride)
            ->setEstimates($estimateList)
            ->calculate()
            ->getRide();

        $this->assertEquals(15.5, $ride->getEstimatedDistance());
        $this->assertEquals(4.1, $ride->getEstimatedDuration());
        $this->assertEquals(550, $ride->getEstimatedParticipants());
    }

    public function testCalculatorWithThreeEstimates(): void
    {
        $rideEstimateCalculator = new RideEstimateCalculator();

        $ride = new Ride();

        $estimateList = [
            (new RideEstimate())
                ->setRide($ride)
                ->setEstimatedDistance(10.5)
                ->setEstimatedDuration(3.5)
                ->setEstimatedParticipants(500),
            (new RideEstimate())
                ->setRide($ride)
                ->setEstimatedDistance(20.5)
                ->setEstimatedDuration(4.7)
                ->setEstimatedParticipants(600),
            (new RideEstimate())
                ->setRide($ride)
                ->setEstimatedParticipants(500),
        ];

        $ride = $rideEstimateCalculator
            ->setRide($ride)
            ->setEstimates($estimateList)
            ->calculate()
            ->getRide();

        $this->assertEquals(15.5, $ride->getEstimatedDistance());
        $this->assertEquals(4.1, $ride->getEstimatedDuration());
        $this->assertEquals(534, $ride->getEstimatedParticipants());
    }

    private function calculateParticipants(RideEstimate ...$estimates): ?int
    {
        return (new RideEstimateCalculator())
            ->setRide(new Ride())
            ->setEstimates($estimates)
            ->calculate()
            ->getRide()
            ->getEstimatedParticipants();
    }

    public function testGuestEstimatesCountHalf(): void
    {
        $guest = (new RideEstimate())->setSource(RideEstimate::SOURCE_GUEST)->setEstimatedParticipants(400);
        $user = (new RideEstimate())->setUser(new User())->setEstimatedParticipants(100);

        // (400 * 0,5 + 100) / 1,5
        $this->assertSame(200, $this->calculateParticipants($guest, $user));
    }

    public function testGuestEstimatesAloneKeepTheirAverage(): void
    {
        $this->assertSame(300, $this->calculateParticipants(
            (new RideEstimate())->setSource(RideEstimate::SOURCE_GUEST)->setEstimatedParticipants(400),
            (new RideEstimate())->setSource(RideEstimate::SOURCE_GUEST)->setEstimatedParticipants(200),
        ));
    }

    public function testEstimatesOfServicesWithoutUserCountFully(): void
    {
        $this->assertSame(250, $this->calculateParticipants(
            (new RideEstimate())->setSource('app')->setEstimatedParticipants(400),
            (new RideEstimate())->setUser(new User())->setEstimatedParticipants(100),
        ));
    }

    public function testAnAccountCountsOncePerValue(): void
    {
        $ride = new Ride();
        $user = new User();
        $estimates = [
            (new RideEstimate())->setRide($ride)->setUser($user)->setEstimatedParticipants(900)->setCreatedAt(new \DateTime('2026-01-01')),
            (new RideEstimate())->setRide($ride)->setUser($user)->setEstimatedParticipants(100)->setCreatedAt(new \DateTime('2026-01-03')),
            (new RideEstimate())->setRide($ride)->setUser($user)->setEstimatedParticipants(800)->setCreatedAt(new \DateTime('2026-01-02')),
            (new RideEstimate())->setRide($ride)->setUser($user)->setEstimatedDistance(10.0)->setEstimatedDuration(1.0)->setCreatedAt(new \DateTime('2026-01-04')),
            (new RideEstimate())->setRide($ride)->setUser($user)->setEstimatedDistance(20.0)->setEstimatedDuration(2.0)->setCreatedAt(new \DateTime('2026-01-05')),
            (new RideEstimate())->setRide($ride)->setUser(new User())->setEstimatedParticipants(200)->setEstimatedDistance(30.0),
        ];

        (new RideEstimateCalculator())->setRide($ride)->setEstimates($estimates)->calculate();

        $this->assertSame(150, $ride->getEstimatedParticipants());
        $this->assertSame(25.0, $ride->getEstimatedDistance());
        $this->assertSame(2.0, $ride->getEstimatedDuration());
    }

    public function testValuesOutsideTheFrameDoNotCount(): void
    {
        $ride = new Ride();
        $estimates = [
            (new RideEstimate())->setRide($ride)->setEstimatedDistance(20.0)->setEstimatedDuration(2.0),
            (new RideEstimate())->setRide($ride)->setEstimatedDistance(\INF)->setEstimatedDuration(-6.5),
            (new RideEstimate())->setRide($ride)->setEstimatedDistance(1e9)->setEstimatedDuration(1e9),
        ];

        (new RideEstimateCalculator())->setRide($ride)->setEstimates($estimates)->calculate();

        $this->assertSame(20.0, $ride->getEstimatedDistance());
        $this->assertSame(2.0, $ride->getEstimatedDuration());
    }
}
