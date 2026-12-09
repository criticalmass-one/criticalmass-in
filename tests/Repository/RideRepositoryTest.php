<?php declare(strict_types=1);

namespace Tests\Repository;

use App\Entity\City;
use App\Entity\Ride;
use App\Repository\RideRepository;
use App\Repository\CityRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bridge\PhpUnit\ClockMock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class RideRepositoryTest extends KernelTestCase
{
    private ?EntityManagerInterface $entityManager = null;

    private RideRepository $rideRepository;

    protected function setUp(): void
    {
        $kernel = self::bootKernel();
        $this->entityManager = $kernel->getContainer()->get('doctrine')->getManager();

        $rideRepository = $this->entityManager->getRepository(Ride::class);

        if (!$rideRepository instanceof RideRepository) {
            self::fail(sprintf('Expected %s, got %s', RideRepository::class, get_debug_type($rideRepository)));
        }

        $this->rideRepository = $rideRepository;
    }

    public function testFindFrontpageRidesExcludesInactiveCityRides(): void
    {
        $inactiveCity = $this->entityManager->getRepository(City::class)->findOneBy(['city' => 'Ghosttown']);

        if (!$inactiveCity) {
            $this->markTestSkipped('Inactive city fixture not found');
        }

        $this->assertLessThan(CityRepository::ACTIVITY_SCORE_THRESHOLD, $inactiveCity->getActivityScore(), 'Test requires inactive city with low score');

        $rides = $this->entityManager->getRepository(Ride::class)->findFrontpageRides();

        foreach ($rides as $ride) {
            $this->assertNotEquals(
                $inactiveCity->getId(),
                $ride->getCity()->getId(),
                'Frontpage rides should not include rides from inactive cities'
            );
        }
    }

    public function testFindFrontpageRidesIncludesActiveCityRides(): void
    {
        $rides = $this->entityManager->getRepository(Ride::class)->findFrontpageRides();

        if (empty($rides)) {
            $this->markTestSkipped('No frontpage rides in test date range');
        }

        foreach ($rides as $ride) {
            $city = $ride->getCity();
            $this->assertTrue(
                $city->getActivityScore() === null || $city->getActivityScore() >= CityRepository::ACTIVITY_SCORE_THRESHOLD,
                sprintf('Ride from city %s should have activity score >= %s or NULL', $city->getCity(), CityRepository::ACTIVITY_SCORE_THRESHOLD)
            );
        }
    }

    #[Group('time-sensitive')]
    public function testFindCurrentRideForCityIncludesRecentlyStartedRide(): void
    {
        [$city, $lastPastRide] = $this->getCityWithLastPastRide();

        // two hours after the start the ride still counts as current
        $mockedNow = (clone $lastPastRide->getDateTime())->modify('+2 hours');
        ClockMock::register(RideRepository::class);
        ClockMock::withClockMock((int) $mockedNow->format('U'));

        $currentRide = $this->rideRepository->findCurrentRideForCity($city);

        $this->assertNotNull($currentRide);

        // Mehrere Hamburger Fahrten koennen auf denselben Zeitpunkt fallen; die
        // Methode entscheidet dann nach der kleineren ID. Erwartet wird also die
        // frueheste Fahrt im Karenzfenster, bei Gleichstand die kleinste ID.
        $threshold = (clone $mockedNow)->modify(sprintf('-%d hours', RideRepository::CURRENT_RIDE_GRACE_HOURS));
        $expectedRide = null;

        foreach ($this->rideRepository->findRidesForCity($city) as $ride) {
            if ($ride->getDateTime() < $threshold) {
                continue;
            }

            if (null === $expectedRide
                || $ride->getDateTime() < $expectedRide->getDateTime()
                || ($ride->getDateTime() == $expectedRide->getDateTime() && $ride->getId() < $expectedRide->getId())
            ) {
                $expectedRide = $ride;
            }
        }

        $this->assertNotNull($expectedRide);
        // die gefundene Tour hat zum gestellten Zeitpunkt schon begonnen
        $this->assertLessThanOrEqual($mockedNow, $currentRide->getDateTime());
        $this->assertEquals($expectedRide->getId(), $currentRide->getId());
    }

    #[Group('time-sensitive')]
    public function testFindCurrentRideForCityExcludesRideAfterGracePeriod(): void
    {
        [$city, $lastPastRide] = $this->getCityWithLastPastRide();

        // one minute past the grace period the ride is not current anymore
        ClockMock::register(RideRepository::class);
        ClockMock::withClockMock(
            (int) (clone $lastPastRide->getDateTime())
                ->modify(sprintf('+%d hours +1 minute', RideRepository::CURRENT_RIDE_GRACE_HOURS))
                ->format('U')
        );

        $currentRide = $this->rideRepository->findCurrentRideForCity($city);

        // entweder gar keine aktuelle Tour mehr oder eine spaetere
        $this->assertTrue(
            null === $currentRide || $currentRide->getDateTime() > $lastPastRide->getDateTime(),
            'A ride that started more than the grace period ago must not be current anymore'
        );
    }

    /** @return array{City, Ride} */
    private function getCityWithLastPastRide(): array
    {
        $city = $this->entityManager->getRepository(City::class)->findOneBy(['city' => 'Hamburg']);
        $this->assertNotNull($city, 'Hamburg fixture not found');

        $lastPastRide = null;
        $now = new \DateTime();

        foreach ($this->rideRepository->findRidesForCity($city, 'DESC') as $ride) {
            if ($ride->getDateTime() < $now) {
                $lastPastRide = $ride;
                break;
            }
        }

        $this->assertNotNull($lastPastRide, 'No past Hamburg ride in fixtures');

        return [$city, $lastPastRide];
    }

    protected function tearDown(): void
    {
        ClockMock::withClockMock(false);

        parent::tearDown();
        $this->entityManager = null;
    }
}
